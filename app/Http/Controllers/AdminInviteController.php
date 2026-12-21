<?php

namespace App\Http\Controllers;

use App\Models\Shop;
use App\Models\User;
use App\Http\Resources\UserResource;
use App\Models\AdminInvite;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

class AdminInviteController extends Controller
{
    const EXPIRY_HOURS = 48;

    // List pending invites (admin only)
    public function index()
    {
        $invites = AdminInvite::with('inviter:id,firstname,surname')
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->latest()
            ->get();

        return response()->json(['invites' => $invites], 200);
    }

    // Send an invite (admin only)
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $email = strtolower($request->input('email'));

        // Someone who already has an account can be invited too: they confirm with their password
        $existing = User::whereRaw('LOWER(email) = ?', [$email])->first();

        if ($existing && ($problem = $this->cannotBecomeAdmin($existing))) {
            return response()->json(['message' => $problem], 422);
        }

        DB::beginTransaction();
        try {
            // Only one live invite per email
            AdminInvite::where('email', $email)->whereNull('accepted_at')->delete();

            $token = Str::random(64);

            $invite = AdminInvite::create([
                'email' => $email,
                'token_hash' => hash('sha256', $token),
                'invited_by' => $request->user()->id,
                'expires_at' => now()->addHours(self::EXPIRY_HOURS),
            ]);

            $url = config('app.frontend_url') . '/admin/accept-invite?token=' . $token;

            Mail::send('emails.admin-invite', [
                'inviter' => $request->user(),
                'url' => $url,
                'hours' => self::EXPIRY_HOURS,
                'existing' => (bool) $existing,
            ], function ($message) use ($email) {
                $message->to($email)->subject('You have been invited as an admin');
            });

            DB::commit();
            return response()->json([
                'message' => 'Invite sent successfully.',
                'existing_user' => (bool) $existing,
                'invite' => $invite,
            ], 201);
        } catch (\Exception $e) {
            report($e);
            DB::rollBack();
            return response()->json([
                'message' => 'An error occurred while sending the invite.',
                'errors' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    // Revoke a pending invite (admin only)
    public function destroy($id)
    {
        $invite = AdminInvite::whereNull('accepted_at')->find($id);

        if (!$invite) {
            return response()->json(['message' => 'Invite not found.'], 404);
        }

        $invite->delete();

        return response()->json(['message' => 'Invite revoked.'], 200);
    }

    // Check a token and return the invited email (public)
    public function show($token)
    {
        $invite = AdminInvite::findValid($token);

        if (!$invite) {
            return response()->json([
                'message' => 'This invite is invalid or has expired.',
            ], 410);
        }

        return response()->json([
            'email' => $invite->email,
            'existing_user' => User::whereRaw('LOWER(email) = ?', [strtolower($invite->email)])->exists(),
        ], 200);
    }

    // Accept an invite (public). A new person creates an account; someone who already has one confirms with their password.
    public function accept(Request $request)
    {
        $validator = Validator::make($request->all(), ['token' => 'required|string']);

        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $token = $request->input('token');
        $preview = AdminInvite::findValid($token);

        if (!$preview) {
            return response()->json(['message' => 'This invite is invalid or has expired.'], 410);
        }

        $isExisting = User::whereRaw('LOWER(email) = ?', [strtolower($preview->email)])->exists();

        $validator = Validator::make($request->all(), $isExisting
            ? ['password' => 'required|string']
            : [
                'firstname' => 'required|string',
                'surname' => 'required|string',
                'phone' => 'required|string|regex:/^0[789][01]\d{8}$/|unique:users,phone',
                'password' => 'required|string|confirmed|regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@$!%*?&])[A-Za-z\d@$!%*?&]{8,}$/',
            ]);

        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        // Stops password guessing on an existing account through a stolen link
        $attemptKey = 'invite-accept:' . $preview->id;

        if ($isExisting && RateLimiter::tooManyAttempts($attemptKey, 5)) {
            return response()->json(['message' => 'Too many wrong passwords. Ask for a new invite.'], 429);
        }

        DB::beginTransaction();
        try {
            // Lock the row so one invite can't be used twice at the same time
            $invite = AdminInvite::where('token_hash', hash('sha256', $token))
                ->whereNull('accepted_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (!$invite) {
                DB::rollBack();
                return response()->json(['message' => 'This invite is invalid or has expired.'], 410);
            }

            if (RateLimiter::tooManyAttempts($attemptKey, 5)) {
                DB::rollBack();
                return response()->json(['message' => 'Too many wrong passwords. Ask for a new invite.'], 429);
            }

            $user = User::whereRaw('LOWER(email) = ?', [strtolower($invite->email)])->lockForUpdate()->first();

            if ($user) {
                if ($problem = $this->cannotBecomeAdmin($user)) {
                    DB::rollBack();
                    return response()->json(['message' => $problem], 422);
                }

                if (!Hash::check($request->input('password'), $user->password)) {
                    DB::rollBack();
                    RateLimiter::hit($attemptKey, 3600);

                    return response()->json([
                        'message' => 'Validation failed.',
                        'errors' => ['password' => ['That password is not correct.']],
                    ], 422);
                }

                $user->tokens()->delete();
                $user->role = 'admin';
                $user->email_verified_at ??= now();
                $user->save();
            } else {
                $user = new User();
                $user->firstname = $request->input('firstname');
                $user->surname = $request->input('surname');
                $user->email = $invite->email;
                $user->phone = $request->input('phone');
                $user->password = $request->input('password');
                $user->role = 'admin';
                // The invite email proves ownership of the address
                $user->email_verified_at = now();
                $user->save();
            }

            $invite->accepted_at = now();
            $invite->save();

            $apiToken = $user->createToken('user_token')->plainTextToken;

            DB::commit();
            RateLimiter::clear($attemptKey);

            return response()->json([
                'message' => 'You are now an admin.',
                'token' => $apiToken,
                'user' => new UserResource($user),
            ], $isExisting ? 200 : 201);
        } catch (\Exception $e) {
            report($e);
            DB::rollBack();
            return response()->json([
                'message' => 'An error occurred while creating the admin account.',
                'errors' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    // Why this existing account can't be made an admin (null when it can)
    private function cannotBecomeAdmin(User $user): ?string
    {
        if ($user->role === 'admin') {
            return 'This person is already an admin.';
        }

        if ($user->role === 'vendor' && Shop::where('vendor_id', $user->id)->exists()) {
            return 'This person is a vendor with a shop. A vendor can\'t also be an admin; use a different email address.';
        }

        return null;
    }

    private function invalid($validator)
    {
        return response()->json([
            'message' => 'Validation failed.',
            'errors' => $validator->errors(),
        ], 422);
    }
}

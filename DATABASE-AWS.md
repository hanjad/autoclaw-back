# AWS RDS PostgreSQL for Render

Set up the database before following [DEPLOY-RENDER.md](DEPLOY-RENDER.md). This guide assumes the Render service is in
Frankfurt and uses PostgreSQL. RDS is a separate, billable AWS service; check current pricing and backup requirements
before creating a production database.

## 1. Create the RDS instance

1. In the AWS Console, switch to **Europe (Frankfurt) `eu-central-1`**, open **RDS**, and choose **Create database**.
2. Choose **Standard create**, **PostgreSQL**, a currently supported engine version, and an instance/storage size appropriate
   for your workload and budget. The free-tier template is only suitable if your AWS account and selected options qualify.
3. Set a DB instance identifier such as `autoclaw-db`. Set the initial database name to **`autoclaw`**.
4. Set a master username and generate a strong, unique password. Store the password in a password manager or AWS Secrets
   Manager; do not put credentials in the repository, a URL, or a command line.
5. Under **Connectivity**, select a VPC with a route that lets the Render service reach RDS. Set **Public access** to
   **Yes** for a standard Render service connecting over the public internet. This does not mean opening the database to
   everyone: the security group in section 2 must restrict inbound traffic to Render's outbound IP ranges.
6. Create or select a dedicated VPC security group for this database (for example, `autoclaw-rds`). Do not leave an
   inbound database rule open to `0.0.0.0/0` or `::/0`.
7. Leave automated backups enabled for production. Review the remaining options, create the database, and wait until its
   status is **Available**.

## 2. Allow connections from Render only

1. In the Render dashboard, open the API web service and find its **Outbound IPs** for the Frankfurt region. Use the
   ranges shown for that service/account; they are the source addresses AWS must allow. Check them again if the service's
   region or Render plan changes.
2. In AWS, open **EC2 → Security Groups**, select the RDS security group, and edit its **Inbound rules**. Add one rule for
   each Render IPv4 CIDR range:
   - Type: **PostgreSQL**
   - Protocol/port: **TCP 5432**
   - Source: the specific Render outbound CIDR
3. Do not use `0.0.0.0/0` (or `::/0`) as the source. Do not add a rule for your whole office/home network as a production
   workaround. If Render does not provide suitable stable outbound ranges for your service, arrange a supported static
   egress or private-network option before exposing the database.
4. Confirm the RDS instance is attached to this security group. Keep its inbound rules limited to the required Render
   ranges; do not add public database access for convenience.

## 3. Create the application login and test it

Use `psql` or a trusted PostgreSQL client on a machine whose public IP is temporarily allowed by the RDS security group.
For this one-time setup, add that exact IP as a temporary PostgreSQL inbound rule, then remove the rule as soon as setup
and testing are complete. Keep the Render ranges in place.

Connect as the RDS master user to the `autoclaw` database. For example, with `psql` (it prompts for the master password):

```text
psql "host=<RDS-endpoint> port=5432 dbname=autoclaw user=<master-username> sslmode=require"
```

In the `psql` prompt, create a separate login for the app, set its password using the password prompt, and make it owner
of this app database so Laravel can run migrations:

```text
CREATE ROLE autoclaw_app LOGIN;
\password autoclaw_app
ALTER DATABASE autoclaw OWNER TO autoclaw_app;
GRANT USAGE, CREATE ON SCHEMA public TO autoclaw_app;
\q
```

Reconnect as `autoclaw_app` with `sslmode=require` and confirm the connection succeeds. Keep the application password in
your password manager or secret store. Never commit it or include it in a command that may be saved in shell history.

## 4. Set the Render database values

Copy these values into the Blueprint prompts or the Render service's Environment settings:

| Render variable | Value |
|---|---|
| `DB_HOST` | The RDS instance's **Endpoint** hostname only (no `https://` and no port); find it under RDS **Connectivity & security** |
| `DB_PORT` | `5432` |
| `DB_DATABASE` | `autoclaw` |
| `DB_USERNAME` | `autoclaw_app` |
| `DB_PASSWORD` | The application login password |
| `DB_CONNECTION` | `pgsql` |
| `DB_SSLMODE` | `require` |

Keep the RDS endpoint and credentials private. After setting the values, return to [DEPLOY-RENDER.md](DEPLOY-RENDER.md)
to apply the Blueprint and verify the deployment.

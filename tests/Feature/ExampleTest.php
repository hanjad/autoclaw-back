<?php

test('the API root sends visitors to the frontend', function () {
    config(['app.frontend_url' => 'https://shop.example.com']);

    $this->get('/')->assertRedirect('https://shop.example.com');
});

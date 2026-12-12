<?php

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

test('public contact returns 503 when recaptcha secret is not configured', function () {
    Config::set('services.recaptcha.secret', '');

    $response = $this->postJson('/api/v1/public/contact', [
        'name' => 'Test',
        'email' => 'a@example.com',
        'subject' => 'Hello',
        'message' => 'Body',
        'captcha_token' => 'token',
    ]);

    $response->assertStatus(503);
});

test('public contact returns 422 when recaptcha success is false', function () {
    Config::set('services.recaptcha.secret', 'test-secret');
    Http::fake([
        'https://www.google.com/recaptcha/api/siteverify' => Http::response([
            'success' => false,
            'error-codes' => ['invalid-input-response'],
        ], 200),
    ]);

    $response = $this->postJson('/api/v1/public/contact', [
        'name' => 'Test User',
        'email' => 'user@example.com',
        'subject' => 'General question',
        'message' => 'Message body',
        'captcha_token' => 'bad-token',
    ]);

    $response->assertStatus(422);
    Http::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->url() === 'https://www.google.com/recaptcha/api/siteverify');
});

test('public contact succeeds when recaptcha verifies (v2)', function () {
    Mail::fake();
    Config::set('services.recaptcha.secret', 'test-secret');
    Http::fake([
        'https://www.google.com/recaptcha/api/siteverify' => Http::response([
            'success' => true,
            'challenge_ts' => time(),
            'hostname' => 'localhost',
        ], 200),
    ]);

    $response = $this->postJson('/api/v1/public/contact', [
        'name' => 'Test User',
        'email' => 'user@example.com',
        'subject' => 'General question',
        'message' => 'Message body',
        'captcha_token' => 'ok-token',
    ]);

    $response->assertOk()->assertJson([
        'message' => 'Thank you. We have received your message.',
    ]);
});

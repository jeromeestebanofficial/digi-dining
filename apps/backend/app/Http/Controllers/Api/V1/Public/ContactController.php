<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Public contact form — protected by Google reCAPTCHA v2 (checkbox) server-side verification.
 */
class ContactController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'subject' => ['required', 'string', 'max:120'],
            'message' => ['required', 'string', 'max:8000'],
            'captcha_token' => ['required', 'string', 'max:2048'],
        ]);

        $secret = (string) config('services.recaptcha.secret', '');
        if ($secret === '') {
            Log::error('Contact form: services.recaptcha.secret is not configured');

            return response()->json(['message' => 'Contact form is temporarily unavailable.'], 503);
        }

        try {
            $verify = Http::asForm()
                ->timeout(12)
                ->post('https://www.google.com/recaptcha/api/siteverify', [
                    'secret' => $secret,
                    'response' => $validated['captcha_token'],
                    'remoteip' => $request->ip(),
                ]);
        } catch (Throwable $e) {
            Log::warning('reCAPTCHA request failed', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Could not verify submission. Please try again.'], 503);
        }

        if (! $verify->successful()) {
            return response()->json(['message' => 'Verification failed. Please try again.'], 422);
        }

        $payload = $verify->json();
        if (! is_array($payload) || empty($payload['success'])) {
            Log::info('reCAPTCHA rejected contact submission', [
                'error-codes' => $payload['error-codes'] ?? [],
            ]);

            return response()->json(['message' => 'Verification failed. Please try again.'], 422);
        }

        $to = (string) config('mail.contact_to', 'hello@digidining.com');
        $subjectLine = '[DigiDining Contact] '.$validated['subject'];
        $textBody = "Name: {$validated['name']}\nEmail: {$validated['email']}\nSubject: {$validated['subject']}\n\n{$validated['message']}\n";

        try {
            Mail::raw($textBody, function ($message) use ($validated, $to, $subjectLine): void {
                $message->to($to)
                    ->replyTo($validated['email'], $validated['name'])
                    ->subject($subjectLine);
            });
        } catch (Throwable $e) {
            Log::error('Contact form mail failed', ['error' => $e->getMessage()]);

            return response()->json([
                'message' => 'We could not send your message. Please email us directly at hello@digidining.com.',
            ], 500);
        }

        return response()->json(['message' => 'Thank you. We have received your message.']);
    }
}

<?php

use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\MetaErrorTranslator;
use App\Modules\WhatsAppCloud\Services\WhatsAppCloudDriver;
use Illuminate\Support\Facades\Http;

it('explains Meta errors in plain language with a next step', function (array $error, string $title, bool $reconnect): void {
    $translated = app(MetaErrorTranslator::class)->translate(['error' => $error + ['fbtrace_id' => 'TRACE1']]);

    expect($translated['title'])->toBe($title)
        ->and($translated['action'])->not->toBeEmpty()
        ->and($translated['reconnect'])->toBe($reconnect)
        ->and($translated['trace_id'])->toBe('TRACE1');
})->with([
    'expired token' => [['code' => 190, 'error_subcode' => 463, 'message' => 'Session has expired'], 'Meta access expired', true],
    'missing permission' => [['code' => 200, 'message' => 'Requires pages_messaging'], 'A Meta permission is missing', true],
    '24h window' => [['code' => 131047, 'message' => 'Re-engagement message'], 'The 24-hour reply window has closed', false],
    'payment' => [['code' => 131042, 'message' => 'Business eligibility payment issue'], 'Payment problem', false],
    'template range' => [['code' => 132001, 'message' => 'Template does not exist'], 'Template problem', false],
    'registration range' => [['code' => 133010, 'message' => 'Account not registered'], 'Phone number not ready', true],
    'messenger window' => [['code' => 10, 'error_subcode' => 2018278, 'message' => 'Outside of allowed window'], 'Outside the messaging window', false],
]);

it('falls back to Meta\'s own message for unknown codes', function (): void {
    $translated = app(MetaErrorTranslator::class)->translate(['error' => ['code' => 999999, 'message' => 'Something odd happened']]);

    expect($translated['message'])->toBe('Something odd happened')
        ->and($translated['meta_code'])->toBe('999999')
        ->and($translated['action'])->toContain('support code');
});

it('marks rate limits as retryable', function (): void {
    expect(app(MetaErrorTranslator::class)->translate(['error' => ['code' => 130429]])['retryable'])->toBeTrue();
});

it('shows Meta\'s own reason for a missing or invalid parameter instead of a removed item', function (): void {
    $translated = app(MetaErrorTranslator::class)->translate(['error' => ['code' => 100, 'message' => 'The parameter to is required.']]);

    expect($translated['message'])->toBe('Meta rejected the request: The parameter to is required.')
        ->and($translated['message'])->not->toContain('removed');
});

it('does not call Meta when the WhatsApp recipient has no number', function (): void {
    Http::fake();

    $result = app(WhatsAppCloudDriver::class)->sendMessage(
        new ChannelAccount(['provider_phone_id' => '123']),
        ['phone' => null],
        ['type' => 'text', 'body' => 'Order cancelled'],
    );

    Http::assertNothingSent();
    expect($result['ok'])->toBeFalse()
        ->and($result['error_code'])->toBe('missing_recipient')
        ->and($result['error'])->toContain('no WhatsApp number');
});

it('adds only the code when the explanation already contains Meta\'s text', function (): void {
    $translated = app(MetaErrorTranslator::class)->translate(['error' => ['code' => 2022, 'message' => 'You are restricted']]);

    expect($translated['meta_detail'])->toBe('Meta error code: 2022');
});

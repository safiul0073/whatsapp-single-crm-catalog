<?php

namespace App\Modules\MetaSocial\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MarketingChannels\Services\ChannelManager;
use App\Modules\MarketingChannels\Services\ChannelWebhookIntake;
use App\Modules\MarketingChannels\Services\WebhookSignatureVerifier;
use App\Modules\MetaSocial\Jobs\ForwardMetaWebhookJob;
use App\Modules\MetaSocial\Services\MetaSocialSettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MetaWebhookController extends Controller
{
    public function verify(Request $request, string $token, ChannelManager $channels): Response
    {
        $account = $this->channelForToken($token);

        abort_unless($account && $channels->verifyWebhook($request, $account), 403);

        return response((string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? ''), 200);
    }

    public function receive(Request $request, string $token): Response
    {
        $accounts = ChannelAccount::query()
            ->whereIn('provider', ['messenger', 'instagram'])
            ->where('webhook_verify_token', $token)
            ->get();

        $payload = $request->all();
        $forwardUrls = $request->hasHeader(ForwardMetaWebhookJob::FORWARDED_HEADER)
            ? []
            : app(MetaSocialSettingsService::class)->forwardUrls();

        abort_if($accounts->isEmpty() && $forwardUrls === [], 404);

        $verifier = app(WebhookSignatureVerifier::class);

        if ($accounts->isNotEmpty() && ($rejection = $verifier->rejection($request, (string) $accounts->first()->provider, $accounts->first()))) {
            return $rejection;
        }

        $object = is_string(data_get($payload, 'object')) ? strtolower((string) data_get($payload, 'object')) : null;
        $expectedProvider = match ($object) {
            'page' => 'messenger',
            'instagram' => 'instagram',
            default => null,
        };

        $entries = data_get($payload, 'entry');
        $entries = is_array($entries) ? array_values($entries) : [];
        $matched = [];
        $hasForeignEntry = $entries === [];

        foreach ($entries as $entry) {
            $account = $this->channelForEntry(is_array($entry) ? $entry : [], $accounts, $expectedProvider);

            if ($account) {
                $matched[$account->id]['account'] = $account;
                $matched[$account->id]['entries'][] = $entry;
            } else {
                $hasForeignEntry = true;
            }
        }

        foreach ($matched as $group) {
            app(ChannelWebhookIntake::class)->accept(
                $group['account'],
                (string) $group['account']->provider,
                array_merge($payload, ['entry' => $group['entries']]),
                $request->headers->all(),
            );
        }

        if ($hasForeignEntry && $forwardUrls !== [] && $verifier->verify($request, 'messenger') === WebhookSignatureVerifier::VALID) {
            foreach ($forwardUrls as $baseUrl) {
                ForwardMetaWebhookJob::dispatch($baseUrl, $token, $request->getContent(), (string) $request->header('X-Hub-Signature-256'));
            }

            return response('', 200);
        }

        abort_if($matched === [] && $accounts->isEmpty(), 404);

        return response('', 200);
    }

    protected function channelForEntry(array $entry, $accounts, ?string $expectedProvider = null): ?ChannelAccount
    {
        $entryId = $entry['id'] ?? null;

        if (blank($entryId)) {
            return null;
        }

        $candidates = $expectedProvider !== null
            ? $accounts->where('provider', $expectedProvider)
            : $accounts;

        return $candidates->first(fn (ChannelAccount $account): bool => (string) $account->provider_account_id === (string) $entryId)
            ?? $candidates->first(fn (ChannelAccount $account): bool => in_array((string) $entryId, array_map('strval', array_filter([
                $account->provider_phone_id,
                $account->provider_display_id,
            ])), true));
    }

    protected function channelForToken(string $token): ?ChannelAccount
    {
        return ChannelAccount::query()
            ->whereIn('provider', ['messenger', 'instagram'])
            ->where('webhook_verify_token', $token)
            ->first();
    }
}

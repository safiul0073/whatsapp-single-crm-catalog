<?php

namespace App\Modules\Contacts\Services;

use App\Modules\Contacts\Enums\ContactOptInStatus;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\ContactPreference;
use Illuminate\Support\Str;

/**
 * Which messages a contact agreed to, per channel. A channel they turned off gets no offers or
 * follow-ups; updates about an order in progress do not go through here.
 */
class ContactConsentService
{
    public const CHANNELS = ['email', 'whatsapp', 'app'];

    public const BY_CUSTOMER = 'customer';

    public const BY_CHECKOUT = 'checkout';

    public const BY_EMAIL_LINK = 'email_link';

    public const BY_WHATSAPP_REPLY = 'whatsapp_reply';

    public const BY_STAFF = 'staff';

    private const STOP_WORDS = ['stop', 'stop all', 'unsubscribe', 'opt out', 'বন্ধ', 'বন্ধ করুন', 'parar', 'sair', 'baja', 'إيقاف'];

    private const START_WORDS = ['start', 'subscribe', 'unstop', 'চালু', 'চালু করুন'];

    /**
     * Offers need a yes; a question about an order they received ($marketing false) only needs no "no".
     */
    public function allows(Contact $contact, string $channel, bool $marketing = true): bool
    {
        if ($contact->isOptedOut()) {
            return false;
        }
        $choice = $this->choice($contact, $channel);

        return $choice ?? (! $marketing || $contact->opt_in_status === ContactOptInStatus::Subscribed);
    }

    /** True once the contact has said no to every channel, or asked not to be contacted at all. */
    public function refusesAll(Contact $contact): bool
    {
        return $contact->isOptedOut() || collect(self::CHANNELS)->every(fn (string $channel): bool => $this->choice($contact, $channel) === false);
    }

    /**
     * @return array<string, bool>
     */
    public function marketing(Contact $contact): array
    {
        return collect(self::CHANNELS)->mapWithKeys(fn (string $channel): array => [$channel => $this->allows($contact, $channel)])->all();
    }

    /**
     * Saves choices for the channels given. Saying yes lifts an earlier "contact me nowhere", but
     * never a block, and turns on only the channels that were picked.
     *
     * @param  array<string, bool>  $channels
     */
    public function choose(Contact $contact, array $channels, string $source, ?int $userId = null): void
    {
        $channels = array_map(boolval(...), array_intersect_key($channels, array_flip(self::CHANNELS)));
        if ($channels === []) {
            return;
        }
        if (in_array(true, $channels, true) && $contact->blocked_at === null && $contact->isOptedOut()) {
            $contact->update(['opt_in_status' => ContactOptInStatus::Unknown, 'opt_out_at' => null]);
        }
        ContactPreference::query()->updateOrCreate(['contact_id' => $contact->id], [...$channels, 'source' => $source, 'changed_by' => $userId]);
        $contact->unsetRelation('preference');
    }

    /**
     * A yes ticked at checkout. A guest can type any phone number, so this never overrides what the
     * contact already chose.
     */
    public function grantIfUnset(Contact $contact, string $source): void
    {
        if ($contact->isOptedOut()) {
            return;
        }
        $this->choose($contact, array_fill_keys(array_filter(self::CHANNELS, fn (string $channel): bool => $this->choice($contact, $channel) === null), true), $source);
    }

    /** Applies a "STOP" or "START" reply. Returns false when the text is an ordinary message. */
    public function applyReply(Contact $contact, string $channel, ?string $body): bool
    {
        $word = Str::lower(trim((string) $body, " \t\n\r\0\x0B.!\"'"));
        $on = match (true) {
            in_array($word, self::STOP_WORDS, true) => false,
            in_array($word, self::START_WORDS, true) => true,
            default => null,
        };
        if ($on === null) {
            return false;
        }
        $this->choose($contact, [$channel => $on], self::BY_WHATSAPP_REPLY);

        return true;
    }

    /** After two contacts are merged, a "no" from either one still counts. */
    public function merge(Contact $keep, Contact $delete): void
    {
        $theirs = $delete->preference;
        if (! $theirs) {
            return;
        }
        $merged = [];
        foreach (self::CHANNELS as $channel) {
            $values = array_filter([$this->choice($keep, $channel), $theirs->{$channel}], fn (?bool $value): bool => $value !== null);
            if ($values !== []) {
                $merged[$channel] = ! in_array(false, $values, true);
            }
        }
        if ($merged !== []) {
            ContactPreference::query()->updateOrCreate(['contact_id' => $keep->id], [...$merged, 'source' => $theirs->source, 'changed_by' => $theirs->changed_by]);
            $keep->unsetRelation('preference');
        }
    }

    /** SMS and the social channels have no switch of their own: they stop once every listed channel is off. */
    private function choice(Contact $contact, string $channel): ?bool
    {
        $preference = $contact->preference;
        if (! $preference) {
            return null;
        }
        if (in_array($channel, self::CHANNELS, true)) {
            return $preference->{$channel};
        }

        return collect(self::CHANNELS)->every(fn (string $known): bool => $preference->{$known} === false) ? false : null;
    }
}

<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Decides whether a public-website form submission looks like spam. It only gives a
 * reason: the caller keeps the submission for staff to check and skips the email copy.
 *
 * The forms include site.partials.form-guard, which adds a field people cannot see and
 * the encrypted time the page was opened.
 */
class EnquirySpamFilter
{
    public const TRAP_FIELD = 'homepage_link';

    public const OPENED_FIELD = 'form_opened';

    /** Nobody reads and fills in a form faster than this. */
    public const MINIMUM_SECONDS = 3;

    public static function openedToken(): string
    {
        return Crypt::encryptString((string) now()->getTimestamp());
    }

    public function sentTooFast(mixed $openedToken): bool
    {
        $openedAt = $this->openedAt($openedToken);

        return $openedAt !== null && now()->getTimestamp() - $openedAt < self::MINIMUM_SECONDS;
    }

    /**
     * Why the submission looks like spam, in words staff can read, or null when it does not.
     */
    public function reason(mixed $trap, mixed $openedToken, string $name, string $text): ?string
    {
        if (filled($trap)) {
            return 'Filled in a hidden field that people cannot see';
        }

        if ($this->openedAt($openedToken) === null) {
            return 'Not sent from the form on our website';
        }

        if ($this->hasOutsideLink($name.' '.$text)) {
            return 'Contains a link to another website';
        }

        $phrase = $this->salesPhrase($text);

        return $phrase === null ? null : "Sales wording: \"{$phrase}\"";
    }

    private function openedAt(mixed $openedToken): ?int
    {
        if (! is_string($openedToken) || $openedToken === '') {
            return null;
        }

        try {
            return (int) Crypt::decryptString($openedToken);
        } catch (DecryptException) {
            return null;
        }
    }

    private function hasOutsideLink(string $text): bool
    {
        if (preg_match('/<a\s/i', $text)) {
            return true;
        }

        preg_match_all('~(?:https?://|\bwww\.)[^\s<>"\']+~i', $text, $links);

        $ownHosts = collect([config('group.parent.url'), config('app.url'), ...collect(config('group.companies'))->pluck('url')])
            ->map(fn (?string $url): string => $this->host((string) $url))
            ->filter();

        return collect($links[0])->contains(fn (string $link): bool => ! $ownHosts->contains($this->host($link)));
    }

    private function host(string $url): string
    {
        $url = preg_match('~^https?://~i', $url) ? $url : 'https://'.$url;

        return Str::of((string) parse_url($url, PHP_URL_HOST))->lower()->replaceStart('www.', '')->toString();
    }

    private function salesPhrase(string $text): ?string
    {
        $text = Str::of($text)->lower()->squish()->toString();

        return collect(config('website.spam_phrases'))
            ->first(fn (string $phrase): bool => preg_match('/\b'.preg_quote($phrase, '/').'\b/u', $text) === 1);
    }
}

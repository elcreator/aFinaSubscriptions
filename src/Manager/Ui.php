<?php

namespace Elcreator\aFinaSubscriptions\Manager;

use Elcreator\aFinaSubscriptions\Support\Amount;
use Illuminate\Contracts\Translation\Translator;

/** What the module views need besides their data: translations, links and the CSRF token. */
final class Ui
{
    public function __construct(private ?Translator $translator, public readonly string $base, public readonly string $csrf)
    {
    }

    /** @param array<string, mixed> $replace */
    public function t(string $key, array $replace = []): string
    {
        $full = 'aFinaSubscriptions::global.' . $key;

        return $this->translator === null ? $key : (string) $this->translator->get($full, $replace);
    }

    /** @param array<string, scalar|null> $query */
    public function url(array $query = []): string
    {
        $query = array_filter($query, static fn ($v) => $v !== null && $v !== '');

        return $this->base . ($query === [] ? '' : '?' . http_build_query($query));
    }

    public function action(string $path): string
    {
        return $this->base . '/' . ltrim($path, '/');
    }

    /** Minor units as an amount with its currency, e.g. `6.90 EUR`. */
    public function money(int $minor, string $currency): string
    {
        return Amount::format($minor, $currency);
    }

    /** A stored time as the manager reads it, in UTC. */
    public function when(?string $time): string
    {
        return $time === null || $time === '' ? '—' : substr($time, 0, 10) . ' ' . substr($time, 11, 5);
    }

    /**
     * The last minute of the withdrawal window, in the zone it is counted in.
     *
     * @param array{closes_at: ?string, zone: string} $window
     */
    public function until(array $window): string
    {
        return $window['closes_at'] === null ? '—' : (new \DateTimeImmutable($window['closes_at']))->modify('-1 minute')
            ->setTimezone(new \DateTimeZone($window['zone']))->format('Y-m-d H:i') . ' (' . $window['zone'] . ')';
    }

    /** A refusal code (`code` or `code:provider code`) as a message. */
    public function failure(string $failure): string
    {
        [$code, $detail] = array_pad(explode(':', $failure, 2), 2, null);
        $message = $code === 'forbidden' || $code === 'not_found' || $code === 'config_invalid' ? $this->t('ui_failure_' . $code) : $this->t('refused_' . $code);

        return $detail === null ? $message : $message . ' (' . $detail . ')';
    }
}

<?php

namespace Elcreator\aFinaSubscriptions\Manager;

use Elcreator\aFinaSubscriptions\Admin\Reads;
use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Plans\InvalidPlanConfig;
use Elcreator\aFinaSubscriptions\Privacy\ReasonReviews;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Refunds\Revocations;
use Elcreator\aFinaSubscriptions\Security\Forbidden;
use Elcreator\aFinaSubscriptions\Security\Gate;
use Elcreator\aFinaSubscriptions\Security\Permissions;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionRefused;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Illuminate\Container\Container;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Subscriptions module: Plans, Subscribers and one member's page with the history. Viewing needs
 * subscriptions_view; the refund forms are shown and accepted only with subscriptions_refund and aFina's afina_refund.
 */
final class ModuleController
{
    public const TABS = ['plans', 'subscribers', 'reasons'];
    public const NOTICES = ['refunded', 'withdrawn', 'retried', 'cancel_failed', 'cancel_pending', 'revoked', 'reason_cleared'];

    public function index(Request $request): Response
    {
        return $this->page($request, $request->query->all());
    }

    /** "Refund last invoice and end now", with a reason. */
    public function refund(Request $request): Response
    {
        return $this->change($request, 'refunded', fn (Refunds $refunds, string $id) => $refunds->endNow($id, self::field($request, 'reason'), 'manager',
            self::credits($request)));
    }

    /** A withdrawal declared at a given time: the pro-rata refund of the first period. */
    public function withdraw(Request $request): Response
    {
        return $this->change($request, 'withdrawn', fn (Refunds $refunds, string $id) => $refunds->withdraw($id,
            self::withdrawnAt(self::field($request, 'withdrawn_at')), self::field($request, 'reason'), 'manager', self::credits($request)));
    }

    /** Asks again for a period's refund that failed after access ended, or for its provider cancel. */
    public function retry(Request $request): Response
    {
        return $this->change($request, 'retried', fn (Refunds $refunds, string $id) => $refunds->retry($id, self::field($request, 'period')));
    }

    /** The manager's decision on credits a refund made elsewhere may take back. */
    public function revoke(Request $request): Response
    {
        $id = self::field($request, 'subscription');
        $app = Container::getInstance();
        $units = self::field($request, 'revoke');

        try {
            $gate = $app->make(Gate::class);
            $gate->requireRefund();

            if (filter_var($units, FILTER_VALIDATE_INT) === false) {
                throw new SubscriptionRefused('revoke_out_of_range');
            }

            $app->make(Revocations::class)->decide(self::field($request, 'revocation'), (int) $units, $gate->actorId('manager'),
                self::field($request, 'reason'), $app->make(Clock::class)->now());
        } catch (Forbidden) {
            return $this->page($request, ['member' => $id], 'forbidden', 403);
        } catch (SubscriptionRefused $e) {
            return $this->page($request, ['member' => $id], $e->refusal, 422);
        }

        return new RedirectResponse(self::moduleUrl($request) . '?' . http_build_query(['member' => $id, 'notice' => 'revoked']), 303, ['Cache-Control' => 'no-store']);
    }

    /** The address of a form, opened as a page. */
    public function reload(Request $request, string $action): Response
    {
        return new RedirectResponse(self::moduleUrl($request) . ($action === 'clear-reason' ? '?tab=reasons' : ''), 303, ['Cache-Control' => 'no-store']);
    }

    /** Blanks a free-text reason an erasure marked for review, once the operator has checked it. */
    public function clearReason(Request $request): Response
    {
        $app = Container::getInstance();

        try {
            $gate = $app->make(Gate::class);
            $gate->require(Permissions::MANAGE);
            $id = self::field($request, 'id');
            $app->make(ReasonReviews::class)->clear(self::field($request, 'table'), ctype_digit($id) ? (int) $id : 0, $gate->actorId('manager'));
        } catch (Forbidden) {
            return $this->page($request, ['tab' => 'reasons'], 'forbidden', 403);
        } catch (SubscriptionRefused $e) {
            return $this->page($request, ['tab' => 'reasons'], $e->refusal, 422);
        }

        return new RedirectResponse(self::moduleUrl($request) . '?' . http_build_query(['tab' => 'reasons', 'notice' => 'reason_cleared']), 303, ['Cache-Control' => 'no-store']);
    }

    /**
     * Credits per kind from the refund form; empty fields are left to the proposal, all empty: decide once confirmed.
     *
     * @return array<string, string>|null
     */
    private static function credits(Request $request): ?array
    {
        $given = $request->request->all()['revoke'] ?? null;

        if (!is_array($given)) {
            return null;
        }

        $credits = array_filter(array_map(static fn ($v) => is_scalar($v) ? trim((string) $v) : '', $given), static fn ($v) => $v !== '');

        return $credits === [] ? null : $credits;
    }

    /** @param callable(Refunds, string): \Elcreator\aFinaSubscriptions\Refunds\RefundReceipt $call */
    private function change(Request $request, string $notice, callable $call): Response
    {
        $id = self::field($request, 'subscription');
        $app = Container::getInstance();

        try {
            $receipt = $call($app->make(Refunds::class), $id);
        } catch (Forbidden) {
            return $this->page($request, ['member' => $id], 'forbidden', 403);
        } catch (SubscriptionRefused $e) {
            return $this->page($request, ['member' => $id], $e->refusal . ($e->providerCode === null ? '' : ':' . $e->providerCode), 422);
        }

        // Access ended, but the provider did not take the cancel (yet): the member may still be billed; a repeat asks again.
        $notice = match (true) {
            in_array($receipt->providerCancel, Refunds::CANCEL_DONE, true) => $notice,
            in_array($receipt->providerCancel, Refunds::CANCEL_OPEN, true) => 'cancel_pending',
            default => 'cancel_failed',
        };

        return new RedirectResponse(self::moduleUrl($request) . '?' . http_build_query(['member' => $id, 'notice' => $notice]), 303, ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string, mixed> $query
     * @param string|null $failure a refusal code (`code` or `code:provider code`)
     */
    private function page(Request $request, array $query, ?string $failure = null, int $status = 200): Response
    {
        $app = Container::getInstance();
        $gate = $app->make(Gate::class);
        $ui = new Ui($app->bound('translator') ? $app->make('translator') : null, self::moduleUrl($request), self::csrfToken());

        if (!$gate->can(Permissions::VIEW)) {
            return $this->html('aFinaSubscriptions::manager.denied', ['ui' => $ui], 403);
        }

        $member = self::scalar($query['member'] ?? '');
        $tab = $member !== '' ? 'member' : (in_array($query['tab'] ?? null, self::TABS, true) ? (string) $query['tab'] : 'subscribers');
        $filters = array_filter(['status' => self::scalar($query['status'] ?? ''), 'environment' => self::scalar($query['environment'] ?? ''),
            'user' => self::scalar($query['user'] ?? ''), 'page' => self::scalar($query['page'] ?? '')], static fn ($v) => $v !== '');
        $reads = $app->make(Reads::class);

        try {
            $data = match ($tab) {
                'plans' => $reads->plans(),
                'reasons' => $reads->reasonReviews(true, null, (int) ($filters['page'] ?? 1)),
                'member' => $reads->member($member),
                default => $reads->subscribers($filters),
            };
        } catch (InvalidPlanConfig) {
            [$data, $failure, $status] = [null, 'config_invalid', 500];
        }

        if ($tab === 'member' && $data === null && $failure === null) {
            [$failure, $status] = ['not_found', 404];
        }

        $notice = in_array($query['notice'] ?? null, self::NOTICES, true) ? (string) $query['notice'] : null;

        return $this->html('aFinaSubscriptions::manager.page', [
            'ui' => $ui,
            'tab' => $tab,
            'filters' => $filters,
            'statuses' => Status::ALL,
            'data' => $data,
            'addresses' => $member === '' ? $reads->payerAddresses() : null,
            'holidays' => $member === '' ? $reads->withdrawalHolidays() : null,
            'canRefund' => $gate->canRefund(),
            'canManage' => $gate->can(Permissions::MANAGE),
            'notice' => $failure === null ? $notice : null,
            'failure' => $failure,
        ], $status);
    }

    /** @param array<string, mixed> $data */
    private function html(string $view, array $data, int $status): Response
    {
        $html = Container::getInstance()->make('view')->make($view, $data)->render();

        return new Response($html, $status, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** The module root: `registerRoutingModule()` prefixes the routes with `modules/<md5 of the module name>`. */
    public static function moduleUrl(Request $request): string
    {
        return rtrim($request->getBaseUrl(), '/') . '/modules/' . md5(aFinaSubscriptionsServiceProvider::NAME);
    }

    /** The manager session's token, which VerifyCsrfToken compares with; empty without a session (and so refused). */
    private static function csrfToken(): string
    {
        try {
            if (function_exists('csrf_token')) {
                return (string) csrf_token();
            }
        } catch (\Throwable) {
            // No session store.
        }

        return isset($_SESSION['_token']) && is_string($_SESSION['_token']) ? $_SESSION['_token'] : '';
    }

    /** A `datetime-local` value (UTC, as the form says) as a stored time; anything else as given, refused later. */
    private static function withdrawnAt(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $value) ? $value . ':00.000Z' : $value;
    }

    private static function field(Request $request, string $key): string
    {
        return trim(self::scalar($request->request->get($key)));
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? mb_substr((string) $value, 0, 255) : '';
    }
}

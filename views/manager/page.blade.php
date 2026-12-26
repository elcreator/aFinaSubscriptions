{{--
    The Subscriptions module page, rendered into the manager frame by a routing module. Server-rendered, no script:
    reads are links and GET forms, the refund actions are POST forms with the session's CSRF token, shown only to a
    manager who may refund ($canRefund).

    View data: $ui (Ui), $tab (plans, subscribers, reasons or member), $filters, $statuses, $data, $canRefund, $canManage, $notice, $failure, $addresses.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="same-origin">
    <title>{{ $ui->t('title') }} · {{ $ui->t('ui_tab_' . $tab) }}</title>
    <style>
        body { font: 14px/1.45 system-ui, sans-serif; margin: 0; color: #1d2433; background: #f6f7f9; }
        .as-shell { max-width: 1200px; margin: 0 auto; padding: 16px 20px; }
        .as-tabs a { display: inline-block; padding: 6px 12px; margin-right: 4px; border-radius: 6px; text-decoration: none; color: inherit; }
        .as-tabs a[aria-current] { background: #1d2433; color: #fff; }
        table { width: 100%; border-collapse: collapse; background: #fff; margin: 12px 0; }
        th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #e3e6ea; vertical-align: top; }
        th { font-weight: 600; background: #eef0f3; }
        .as-status { display: inline-block; padding: 1px 8px; border-radius: 10px; background: #e3e6ea; }
        .as-status-active { background: #d6f2df; } .as-status-past_due, .as-status-grace { background: #fde7c3; }
        .as-status-canceled { background: #e2e7ff; } .as-status-ended { background: #eee; color: #555; }
        .as-alert { padding: 8px 12px; border-radius: 6px; margin: 12px 0; }
        .as-ok { background: #d6f2df; } .as-error { background: #fbd5d5; }
        .as-muted { color: #667085; }
        .as-actions form { background: #fff; padding: 12px; margin: 12px 0; border: 1px solid #e3e6ea; border-radius: 6px; }
        .as-actions label { display: block; margin: 6px 0; }
        .as-actions input[type=text], .as-actions input[type=datetime-local] { width: 100%; max-width: 480px; padding: 4px 6px; }
        button { padding: 6px 12px; }
        .as-danger { background: #b42318; color: #fff; border: 0; border-radius: 4px; }
    </style>
</head>
<body>
<div class="as-shell">
    <h1>{{ $ui->t('title') }}</h1>

    <nav class="as-tabs" aria-label="{{ $ui->t('title') }}">
        @foreach(\Elcreator\aFinaSubscriptions\Manager\ModuleController::TABS as $name)
            <a href="{{ $ui->url(['tab' => $name]) }}" @if($name === $tab) aria-current="page" @endif>{{ $ui->t('ui_tab_' . $name) }}</a>
        @endforeach
    </nav>

    @if($notice)
        <div class="as-alert {{ in_array($notice, ['cancel_failed', 'cancel_pending'], true) ? 'as-error' : 'as-ok' }}" role="status">{{ $ui->t('ui_notice_' . $notice) }}</div>
    @endif
    @if($failure)
        <div class="as-alert as-error" role="alert">{{ $ui->failure($failure) }}</div>
    @endif

    @if($addresses && !$addresses['required'])
        <div class="as-alert as-error" role="status">{{ $ui->t('ui_address_warning') }}
            @if($addresses['incomplete'] > 0){{ $ui->t('ui_address_incomplete', ['incomplete' => $addresses['incomplete'], 'newest' => $addresses['newest'],
            'missing' => implode(', ', array_map(static fn ($field) => $ui->t('address_field_' . $field) . ' ' . $addresses['missing'][$field], array_keys($addresses['missing'])))]) }}@endif</div>
    @endif

    @if($holidays && ($holidays['seller_country'] === null || $holidays['missing_lists'] || $holidays['unknown_buyers'] || $holidays['invalid']))
        <div class="as-alert as-error" role="status">{{ $ui->t('ui_holidays_warning') }}
            @if($holidays['seller_country'] === null){{ $ui->t('ui_holidays_seller') }}@endif
            @if($holidays['missing_lists']){{ $ui->t('ui_holidays_missing', ['countries' => implode(', ', $holidays['missing_lists'])]) }}@endif
            @if($holidays['unknown_buyers']){{ $ui->t('ui_holidays_buyers', ['count' => $holidays['unknown_buyers']]) }}@endif
            @if($holidays['invalid']){{ $ui->t('ui_holidays_invalid', ['entries' => implode(', ', $holidays['invalid'])]) }}@endif</div>
    @endif

    <main>
    @if($tab === 'plans' && is_array($data))
        <table>
            <thead><tr>
                <th>{{ $ui->t('ui_plan') }}</th><th>{{ $ui->t('ui_level') }}</th><th>{{ $ui->t('ui_interval') }}</th><th>{{ $ui->t('ui_price') }}</th>
                <th>SKU</th><th>{{ $ui->t('ui_price_ref', ['environment' => 'live']) }}</th><th>{{ $ui->t('ui_price_ref', ['environment' => 'test']) }}</th>
                <th>{{ $ui->t('ui_allowances') }}</th><th>{{ $ui->t('ui_with_access') }}</th>
            </tr></thead>
            <tbody>
            @foreach($data as $plan)
                <tr>
                    <td><strong>{{ $plan['title'] }}</strong><br><span class="as-muted">{{ $plan['code'] }}</span></td>
                    <td>{{ $plan['level'] }}</td>
                    <td>{{ $ui->t('ui_interval_' . $plan['interval']) }}</td>
                    <td>{{ $ui->money($plan['amount_minor'], $plan['currency']) }}</td>
                    <td>{{ $plan['sku'] }}</td>
                    <td><code>{{ $plan['price_refs']['live'] ?? '—' }}</code></td>
                    <td><code>{{ $plan['price_refs']['test'] ?? '—' }}</code></td>
                    <td>@foreach($plan['allowances'] as $kind => $quantity){{ $kind }}: {{ $quantity }} @endforeach</td>
                    <td>{{ $plan['subscribers'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @elseif($tab === 'subscribers' && is_array($data))
        <form method="get" action="{{ $ui->base }}">
            <input type="hidden" name="tab" value="subscribers">
            <label>{{ $ui->t('ui_status') }}
                <select name="status">
                    <option value="">{{ $ui->t('ui_all') }}</option>
                    @foreach($statuses as $status)
                        <option value="{{ $status }}" @if(($filters['status'] ?? '') === $status) selected @endif>{{ $ui->t('status_' . $status) }}</option>
                    @endforeach
                </select>
            </label>
            <label>{{ $ui->t('ui_user') }} <input type="text" name="user" value="{{ $filters['user'] ?? '' }}" size="8"></label>
            <button type="submit">{{ $ui->t('ui_filter') }}</button>
        </form>
        <table>
            <thead><tr>
                <th>{{ $ui->t('ui_member') }}</th><th>{{ $ui->t('ui_plan') }}</th><th>{{ $ui->t('ui_status') }}</th><th>{{ $ui->t('ui_period_end') }}</th>
                <th>{{ $ui->t('ui_grace_until') }}</th><th>{{ $ui->t('ui_access_until') }}</th>
            </tr></thead>
            <tbody>
            @forelse($data['rows'] as $row)
                <tr>
                    <td><a href="{{ $ui->url(['member' => $row['id']]) }}">#{{ $row['user_id'] }}</a> <span class="as-muted">{{ $row['email'] ?? '' }}</span>
                        @if($row['environment'] === 'test')<span class="as-status">test</span>@endif</td>
                    <td>{{ $row['plan_title'] ?? $row['plan'] }}</td>
                    <td><span class="as-status as-status-{{ $row['status'] }}">{{ $ui->t('status_' . $row['status']) }}</span></td>
                    <td>{{ $ui->when($row['current_period_end']) }}</td>
                    <td>{{ $ui->when($row['grace_until']) }}</td>
                    <td>{{ $ui->when($row['access_until']) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="as-muted">{{ $ui->t('ui_none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        <p class="as-muted">{{ $ui->t('ui_page', ['page' => $data['page'], 'pages' => $data['pages'], 'total' => $data['total']]) }}
            @if($data['page'] > 1) <a href="{{ $ui->url(array_replace($filters, ['tab' => 'subscribers', 'page' => $data['page'] - 1])) }}">←</a> @endif
            @if($data['page'] < $data['pages']) <a href="{{ $ui->url(array_replace($filters, ['tab' => 'subscribers', 'page' => $data['page'] + 1])) }}">→</a> @endif
        </p>
    @elseif($tab === 'reasons' && is_array($data))
        <p class="as-muted">{{ $ui->t('ui_reasons_hint') }}</p>
        <table>
            <thead><tr><th>{{ $ui->t('ui_reasons_table') }}</th><th>{{ $ui->t('ui_reasons_marked') }}</th><th>{{ $ui->t('ui_reason') }}</th><th></th></tr></thead>
            <tbody>
            @forelse($data['items'] as $item)
                <tr>
                    <td>{{ $ui->t($item['location'] === 'afsub_refunds' ? 'ui_reasons_refund' : 'ui_reasons_revocation') }} #{{ $item['id'] }}
                        <span class="as-muted">({{ $item['subscription_id'] }})</span></td>
                    <td>{{ $ui->when($item['marked_at']) }}</td>
                    <td>{{ $item['reason'] }}</td>
                    <td>@if($canManage)
                        <form method="post" action="{{ $ui->action('clear-reason') }}">
                            <input type="hidden" name="_token" value="{{ $ui->csrf }}">
                            <input type="hidden" name="table" value="{{ $item['location'] }}">
                            <input type="hidden" name="id" value="{{ $item['id'] }}">
                            <button type="submit" class="as-danger">{{ $ui->t('ui_reasons_clear') }}</button>
                        </form>
                    @endif</td>
                </tr>
            @empty
                <tr><td colspan="4" class="as-muted">{{ $ui->t('ui_none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        <p class="as-muted">{{ $ui->t('ui_page', ['page' => $data['page'], 'pages' => $data['pages'], 'total' => $data['count']]) }}
            @if($data['page'] > 1) <a href="{{ $ui->url(['tab' => 'reasons', 'page' => $data['page'] - 1]) }}">←</a> @endif
            @if($data['page'] < $data['pages']) <a href="{{ $ui->url(['tab' => 'reasons', 'page' => $data['page'] + 1]) }}">→</a> @endif
        </p>
    @elseif($tab === 'member' && is_array($data))
        <h2>#{{ $data['user_id'] }} <span class="as-muted">{{ $data['email'] ?? '' }}</span> · {{ $data['plan_title'] ?? $data['plan'] }}
            <span class="as-status as-status-{{ $data['status'] }}">{{ $ui->t('status_' . $data['status']) }}</span></h2>
        <table>
            <tbody>
                <tr><th>{{ $ui->t('ui_environment') }}</th><td>{{ $data['environment'] }}</td><th>{{ $ui->t('ui_provider_status') }}</th><td>{{ $data['provider_status'] ?? '—' }}</td></tr>
                <tr><th>{{ $ui->t('ui_period') }}</th><td>{{ $ui->when($data['current_period_start']) }} – {{ $ui->when($data['current_period_end']) }}</td>
                    <th>{{ $ui->t('ui_grace_until') }}</th><td>{{ $ui->when($data['grace_until']) }}</td></tr>
                <tr><th>{{ $ui->t('ui_access_until') }}</th><td>{{ $ui->when($data['access_until']) }}</td>
                    <th>{{ $ui->t('ui_ended_at') }}</th><td>{{ $ui->when($data['ended_at']) }} @if($data['revoke_reason']) ({{ $ui->t('ui_revoked_' . $data['revoke_reason']) }}) @endif</td></tr>
                @if($data['erasure_requested_at'])
                <tr><th>{{ $ui->t('ui_erasure_requested') }}</th><td colspan="3">{{ $ui->when($data['erasure_requested_at']) }} · {{ $ui->t('ui_erasure_requested_hint') }}</td></tr>
                @endif
                @if($data['erased_at'])
                <tr><th>{{ $ui->t('ui_erased_at') }}</th><td colspan="3">{{ $ui->when($data['erased_at']) }}</td></tr>
                @endif
                @if($data['withdrawal'])
                <tr><th>{{ $ui->t('ui_withdrawal') }}</th><td colspan="3">{{ $ui->t('ui_withdrawal_' . $data['withdrawal']['reason'], ['until' => $ui->until($data['withdrawal'])]) }}</td></tr>
                @endif
            </tbody>
        </table>

        <h3>{{ $ui->t('ui_payments') }}</h3>
        <table>
            <thead><tr><th>{{ $ui->t('ui_paid_at') }}</th><th>{{ $ui->t('ui_billing_reason') }}</th><th>{{ $ui->t('ui_period') }}</th><th>{{ $ui->t('ui_amount') }}</th>
                <th>{{ $ui->t('ui_order') }}</th><th>{{ $ui->t('ui_refunds') }}</th></tr></thead>
            <tbody>
            @forelse($data['paid_periods'] as $period)
                <tr>
                    <td>{{ $ui->when($period['paid_at']) }}</td>
                    <td>{{ $period['billing_reason'] }} @if($period['attention'])<span class="as-status as-status-past_due">{{ $period['attention'] }}</span>@endif</td>
                    <td>{{ $ui->when($period['period_start']) }} – {{ $ui->when($period['period_end']) }}</td>
                    <td>{{ $ui->money($period['amount_minor'], $period['currency']) }}</td>
                    <td>{{ $period['order']['id'] ?? '—' }}</td>
                    <td>
                        @foreach($period['refunds'] as $refund)
                            {{ $ui->money($refund['amount_minor'], $refund['currency']) }} {{ $refund['status'] }} ({{ $refund['origin'] }})<br>
                        @endforeach
                        @if($period['package_refund'])<span class="as-muted">{{ $period['package_refund']['reason'] }} · {{ $period['package_refund']['actor'] }}
                            · {{ $ui->t('ui_provider_cancel') }}: {{ $period['package_refund']['provider_cancel'] ?? '—' }}</span>
                            @if($period['package_refund']['failed_after_end'])<div class="as-alert as-error" role="status">{{ $ui->t('ui_refund_failed_after_end') }}</div>@endif
                            @if($period['package_refund']['cancel'])<div class="as-alert as-error" role="status">{{ $ui->t('ui_cancel_' . $period['package_refund']['cancel']) }}</div>@endif
                            @if($canRefund && ($period['package_refund']['failed_after_end'] || $period['package_refund']['cancel'] !== null))
                            <form method="post" action="{{ $ui->action('retry') }}">
                                <input type="hidden" name="_token" value="{{ $ui->csrf }}">
                                <input type="hidden" name="subscription" value="{{ $data['id'] }}">
                                <input type="hidden" name="period" value="{{ $period['id'] }}">
                                <button type="submit" class="as-danger">{{ $ui->t('ui_retry') }}</button>
                            </form>
                            @endif
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="as-muted">{{ $ui->t('ui_none') }}</td></tr>
            @endforelse
            </tbody>
        </table>

        @if($data['revocations'])
        <h3>{{ $ui->t('ui_credits') }}</h3>
        <table>
            <thead><tr><th>{{ $ui->t('ui_credits_kind') }}</th><th>{{ $ui->t('ui_credits_refunded') }}</th><th>{{ $ui->t('ui_credits_proposed') }}</th>
                <th>{{ $ui->t('ui_credits_decision') }}</th></tr></thead>
            <tbody>
            @foreach($data['revocations'] as $revocation)
                <tr>
                    <td>{{ $revocation['kind'] }} <span class="as-muted">({{ $ui->t('ui_credits_source_' . $revocation['source']) }})</span></td>
                    <td>{{ $ui->money($revocation['refunded_minor'], $revocation['currency']) }}</td>
                    <td>{{ $revocation['proposed'] }}</td>
                    <td>
                        @if($revocation['status'] === 'awaiting')
                            <div class="as-alert" role="status">{{ $ui->t('ui_credits_awaiting') }}</div>
                            @if($canRefund)
                            <form method="post" action="{{ $ui->action('revoke') }}">
                                <input type="hidden" name="_token" value="{{ $ui->csrf }}">
                                <input type="hidden" name="subscription" value="{{ $data['id'] }}">
                                <input type="hidden" name="revocation" value="{{ $revocation['id'] }}">
                                <label>{{ $ui->t('ui_credits_revoke') }} <input type="number" name="revoke" min="0" max="1000" required value="{{ $revocation['proposed'] }}"></label>
                                <label>{{ $ui->t('ui_reason') }} <input type="text" name="reason" maxlength="255"></label>
                                <button type="submit">{{ $ui->t('ui_credits_confirm') }}</button>
                            </form>
                            @endif
                        @else
                            {{ $revocation['revoke'] }} · {{ $revocation['actor'] }} · {{ $ui->when($revocation['decided_at']) }}
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif

        <h3>{{ $ui->t('ui_timeline') }}</h3>
        <table>
            <tbody>
            @foreach($data['timeline'] as $event)
                <tr><td>{{ $ui->when($event['at']) }}</td><td>{{ $ui->t('ui_event_' . $event['kind']) }}</td>
                    <td class="as-muted">@foreach($event['detail'] as $key => $value){{ $key }}: {{ is_scalar($value) ? $value : json_encode($value) }} @endforeach</td></tr>
            @endforeach
            </tbody>
        </table>

        <h3>{{ $ui->t('ui_mails') }}</h3>
        <table>
            <tbody>
            @forelse($data['mails'] as $mail)
                <tr><td>{{ $ui->t('ui_mail_' . $mail['kind']) }}</td><td>{{ $mail['status'] }}</td><td>{{ $ui->when($mail['sent_at']) }}</td>
                    <td class="as-muted">{{ $mail['error'] ?? '' }}</td></tr>
            @empty
                <tr><td class="as-muted">{{ $ui->t('ui_none') }}</td></tr>
            @endforelse
            </tbody>
        </table>

        @if($canRefund)
        <div class="as-actions">
            <form method="post" action="{{ $ui->action('refund') }}">
                <input type="hidden" name="_token" value="{{ $ui->csrf }}">
                <input type="hidden" name="subscription" value="{{ $data['id'] }}">
                <h3>{{ $ui->t('ui_refund_end_now') }}</h3>
                <p class="as-muted">{{ $ui->t('ui_refund_end_now_help') }}</p>
                <label>{{ $ui->t('ui_reason') }} <input type="text" name="reason" required maxlength="255"></label>
                @foreach($data['revoke_preview'] as $kind => $credits)
                <label>{{ $ui->t('ui_credits_revoke_kind', ['kind' => $kind, 'quantity' => $credits['quantity']]) }}
                    <input type="number" name="revoke[{{ $kind }}]" min="0" max="{{ $credits['quantity'] }}" value="{{ $credits['proposed'] }}"></label>
                @endforeach
                <button type="submit" class="as-danger">{{ $ui->t('ui_refund_end_now') }}</button>
            </form>
            @if(($data['withdrawal']['mode'] ?? null) === 'service')
            <form method="post" action="{{ $ui->action('withdraw') }}">
                <input type="hidden" name="_token" value="{{ $ui->csrf }}">
                <input type="hidden" name="subscription" value="{{ $data['id'] }}">
                <h3>{{ $ui->t('ui_withdraw') }}</h3>
                <p class="as-muted">{{ $ui->t('ui_withdraw_help') }}</p>
                <label>{{ $ui->t('ui_withdrawn_at') }} <input type="datetime-local" name="withdrawn_at" required></label>
                <label>{{ $ui->t('ui_reason') }} <input type="text" name="reason" required maxlength="255"></label>
                @foreach($data['revoke_preview'] as $kind => $credits)
                <label>{{ $ui->t('ui_credits_revoke_kind', ['kind' => $kind, 'quantity' => $credits['quantity']]) }}
                    <input type="number" name="revoke[{{ $kind }}]" min="0" max="{{ $credits['quantity'] }}" placeholder="{{ $ui->t('ui_credits_later') }}"></label>
                @endforeach
                <button type="submit" class="as-danger">{{ $ui->t('ui_withdraw') }}</button>
            </form>
            @endif
        </div>
        @endif
    @endif
    </main>
</div>
</body>
</html>

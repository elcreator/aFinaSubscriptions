<?php

return [
    'title' => 'Subscriptions',

    'refused_disabled' => 'Subscriptions are switched off.',
    'refused_invalid_user' => 'Sign in to subscribe.',
    'refused_invalid_environment' => 'This environment cannot take subscriptions.',
    'refused_invalid_intent' => 'The form expired. Reload the page and try again.',
    'refused_unknown_plan' => 'This plan is not offered.',
    'refused_no_connection' => 'No payment connection takes subscriptions yet.',
    'refused_unmapped_price' => 'This plan has no price at the payment provider yet.',
    'refused_withdrawal_consent_required' => 'Please agree to immediate access and to losing your right of withdrawal.',
    'refused_withdrawal_text_outdated' => 'The withdrawal terms changed. Reload the page, read them and agree again.',
    'refused_invalid_consent_time' => 'The form expired. Reload the page and try again.',
    'refused_already_subscribed' => 'You already have a subscription. Change its plan instead.',
    'refused_intent_conflict' => 'This form was already used for another plan. Reload the page.',
    'refused_billing_active' => 'The payment provider still bills your previous subscription. Pay its open invoice or update your payment method instead of starting a new one.',
    'refused_checkout_open' => 'A checkout for another plan is still open. Finish it or try again later.',
    'refused_not_found' => 'No such subscription.',
    'refused_not_linked' => 'The payment provider has not confirmed this subscription yet.',
    'refused_resume_first' => 'Resume the subscription before changing its plan.',
    'refused_past_due' => 'Update your payment method before changing the plan.',
    'refused_not_changeable' => 'This subscription cannot change its plan now.',
    'refused_unknown_current_plan' => 'The current plan is not offered any more; contact us to change it.',
    'refused_currency_mismatch' => 'This plan is billed in another currency.',
    'refused_same_plan' => 'This is your current plan.',
    'refused_already_canceled' => 'This subscription is already canceled.',
    'refused_not_cancelable' => 'This subscription cannot be canceled now.',
    'refused_not_canceled' => 'This subscription is not canceled.',
    'refused_provider_rejected' => 'The payment provider refused the change.',

    'remedy_minimisation' => 'Remove the minimisation policy configured for this consumer id, or allow every member of SubscriptionContract::MINIMISATION, then redeliver.',
    'remedy_config' => 'Fix the levels and plans in the aFinaSubscriptions config (every problem is in the error), then redeliver.',

    // The checkout box per withdrawal mode (config withdrawal.subscription_mode); :days is withdrawal.period_days.
    'withdrawal_text_service' => 'I ask for access to start right away. I know I can still withdraw within :days days of concluding the contract and will then pay for the part already provided, and that I lose the right of withdrawal once the service has been fully provided.',
    'withdrawal_text_content' => 'I ask for the digital content to be supplied right away and I acknowledge that I thereby lose my right of withdrawal.',
];

<?php
/**
 * Copyright © Quissly. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Quissly\Search\Block\Adminhtml;

/**
 * Quissly Billing: the store's plans, this month's usage and its invoices.
 *
 * Everything Quissly's store billing API offers a store after Setup,
 * laid out as the Shopify app's Settings billing column: a current-plan card per product
 * (search, chat) with its status, banners and the plan picker, then Usage and Extra
 * requests; invoices and the card on file on the right. A product with no plan offers the
 * plans to start one. The plan figures come from Quissly Setup (this block extends it).
 */
class Billing extends Setup
{
    /** The products a store can buy, in the order they are shown. */
    public const FAMILIES = ['qsearch', 'qchat'];

    /** Automatic top-up's maximum a month: one block at least, 50 at most (Quissly refuses outside). */
    public const TOPUP_MAX_BLOCKS = 50;

    /** Keepz buys top-ups in blocks of 1,000 requests, 250 at most a month. */
    public const KEEPZ_BLOCK = 1000;
    public const KEEPZ_MAX_BLOCKS = 250;

    /** The maximum suggested when it is first switched on, in blocks. */
    public const TOPUP_DEFAULT_BLOCKS = 3;

    /** The policies the billing screen links to. */
    public const LINKS = [
        'refund' => 'https://quissly.com/legal/refund-policy',
        'terms' => 'https://quissly.com/legal/terms',
        'privacy' => 'https://quissly.com/legal/privacy-policy',
    ];

    /** @var array|null|false Built once per request; false = not built yet */
    private $view = false;

    /**
     * The page's script configuration, as JSON for data-config.
     *
     * @return string
     */
    public function billingConfigJson(): string
    {
        return (string)$this->json->serialize([
            'endpoint' => $this->getUrl('quissly/billing/manage'),
            'reload' => $this->getUrl('quissly/billing/index'),
            'csrf' => ['form_key' => $this->getFormKey()],
            'text' => [
                'working' => (string)__('Working...'),
                'error' => (string)__('Could not reach the server. Try again in a minute.'),
                'payWaiting' => (string)__(
                    'Finish the payment in the tab that opened. This page updates by itself once Quissly has it.'
                ),
                'payTimeout' => (string)__('We have not seen the payment yet. Reload this page once you have paid.'),
                'close' => (string)__('Close'),
                'titleChange' => (string)__('Change your plan'),
                'titleTopup' => (string)__('Buy extra requests'),
                'titleCancel' => (string)__('Cancel your plan?'),
                'titlePay' => (string)__('Waiting for the payment'),
                'titlePayNow' => (string)__('Pay with your saved card'),
                'titleError' => (string)__('Something went wrong'),
                'confirmCancel' => (string)__('Cancel plan'),
                'titleRefund' => (string)__('Request a refund'),
                'titleClaim' => (string)__('Ask for a refund'),
                'confirmRefund' => (string)__('Refund'),
                'sendClaim' => (string)__('Send request'),
                'claimLength' => (string)__('Tell us what happened in %1 to %2 characters.', 10, 4000),
                'claimCount' => (string)__('%1 / %2'),
                'topupRange' => (string)__('Enter a monthly maximum from %1 to %2.'),
            ],
        ]);
    }

    /**
     * Everything the page shows; null when Quissly could not be reached.
     *
     * @return array|null
     */
    public function view(): ?array
    {
        if ($this->view !== false) {
            return $this->view;
        }
        $this->view = null;
        if (!$this->onboarding->isConnected()) {
            return null;
        }
        $websiteId = $this->onboarding->websiteId();
        $plans = $this->billing->plans($websiteId);
        $subscriptions = $this->billing->subscriptions($websiteId);
        $this->planGate->remember((int)$websiteId, $subscriptions, time());
        if ($plans === null || $subscriptions === null) {
            return null;
        }
        $currency = (string)($plans['currency'] ?? 'USD');
        $trialDays = (int)($plans['trial_days'] ?? 0);
        $terms = $this->billing->terms($plans, $subscriptions);
        $open = $terms['open'];
        $eligible = is_array($subscriptions['trial_eligible'] ?? null) ? $subscriptions['trial_eligible'] : [];

        $cards = [];
        $discount = 0;
        foreach ($plans['plans'] as $plan) {
            $card = $this->card($plan, $currency, $trialDays, $open, $eligible, $terms['vat']);
            $cards[(string)$plan['id']] = $card
                + $this->cardWords($plan, $card, $currency, $trialDays, $eligible, $terms)
                + ['raw' => $plan];
            $discount = max($discount, (int)($plan['annual_discount_pct'] ?? 0));
        }
        $live = $this->billing->livePlans($subscriptions);
        $unpaid = $this->billing->unpaid($websiteId, $subscriptions);

        $families = [];
        $meters = [];
        $extras = [];
        $windows = [];
        foreach (self::FAMILIES as $family) {
            $familyCards = array_values(array_filter($cards, static fn (array $c) => $c['family'] === $family));
            usort($familyCards, static fn (array $a, array $b) => $a['sort'] <=> $b['sort']);
            $plan = isset($live[$family])
                ? $this->livePlan($live[$family], $cards, $currency, $terms, $unpaid)
                : null;
            $ended = $plan === null ? $this->endedBanners($family, $cards, $unpaid) : [];
            // Custom plans may cover one product only: the other has nothing to offer.
            if ($plan === null && $familyCards === [] && $ended === []) {
                continue;
            }
            $pickable = array_filter($familyCards, static fn (array $c) => $plan === null
                || ($c['id'] !== $plan['plan_id'] && (!$c['free'] || $plan['can_upgrade_free'])));
            $families[$family] = [
                'label' => $family === 'qchat' ? (string)__('Chat') : (string)__('Search'),
                'cards' => $familyCards,
                'plan' => $plan,
                'ended' => $ended,
                'pick' => $pickable !== [],
            ];
            if ($plan === null) {
                continue;
            }
            $usage = $this->usage($websiteId, $plan['id'], $family === 'qchat' ? 'QChat' : 'QSearch');
            if ($usage !== null) {
                $meters[] = $usage;
                $windows[] = [$usage['from'], $plan['period_end']];
                if ($usage['extra'] > 0 || $plan['extra'] !== null) {
                    $extras[] = $usage + ['plan' => $plan];
                }
            } elseif ($plan['extra'] !== null) {
                $extras[] = ['label' => $family === 'qchat' ? 'QChat' : 'QSearch', 'extra' => 0, 'plan' => $plan];
            }
        }

        $this->view = [
            'billing_open' => $open,
            'annual' => $terms['annual'],
            'provider' => $terms['provider'],
            'unseated' => !empty($subscriptions['unseatable_orders']),
            'discount_pct' => $terms['annual'] ? $discount : 0,
            'families' => $families,
            'meters' => $meters,
            'window' => $this->window($windows),
            'extras' => $extras,
            'invoices' => $this->invoices($websiteId),
        ];
        return $this->view;
    }

    /**
     * For a product with no plan: the one that ended unpaid, which can go on with the card it had.
     *
     * @param string $family
     * @param array $cards Plan cards keyed by plan id
     * @param array $unpaid What StoreBilling::unpaid() answered
     * @return array Banners
     */
    private function endedBanners(string $family, array $cards, array $unpaid): array
    {
        foreach ($unpaid as $id => $item) {
            $card = $cards[(string)($item['plan_id'] ?? '')] ?? null;
            if (($item['state'] ?? '') === 'cancelled' && !empty($item['card_usable'])
                && $card !== null && $card['family'] === $family
            ) {
                return [[
                    'tone' => 'critical',
                    'id' => (string)$id,
                    'op' => 'restart',
                    'action' => (string)__('Continue this plan'),
                    'text' => (string)__(
                        'Your %1 plan ended because its payment failed. Continue it with the same card, '
                        . 'or choose a plan.',
                        $card['name']
                    ),
                    'summary' => $this->savedCardCharge($item),
                ]];
            }
        }
        return [];
    }

    /**
     * What paying an unpaid month charges, and which card.
     *
     * @param array $item One of StoreBilling::unpaid()'s
     * @return string
     */
    private function savedCardCharge(array $item): string
    {
        $amount = $this->money((float)($item['amount'] ?? 0), (string)($item['currency'] ?? 'USD'));
        $last4 = (string)($item['card_last4'] ?? '');
        return $last4 !== ''
            ? (string)__('%1 is charged now to your card ending in %2, VAT included.', $amount, $last4)
            : (string)__('%1 is charged now to your saved card, VAT included.', $amount);
    }

    /**
     * A Keepz month the card did not pay: how much, when it is tried again, and paying it now.
     *
     * @param array|null $item One of StoreBilling::unpaid()'s; null when it could not be read
     * @return array Banner
     */
    private function unpaidBanner(?array $item): array
    {
        if ($item === null) {
            return ['tone' => 'critical', 'text' => (string)__(
                'Your last payment failed. Reload this page in a minute to pay it.'
            )];
        }
        $text = (string)__(
            'This month\'s payment of %1 failed.',
            $this->money((float)($item['amount'] ?? 0), (string)($item['currency'] ?? 'USD'))
        );
        $next = $this->date((string)($item['next_attempt_at'] ?? ''));
        if ($next !== '') {
            $text .= ' ' . (empty($item['last_warning'])
                ? (string)__('Your card is tried again on %1.', $next)
                : (string)__('Your card is tried for the last time on %1; if that fails, the plan ends.', $next));
        }
        $banner = ['tone' => 'critical', 'text' => $text];
        if (!empty($item['card_usable']) && ($item['attempts_left'] ?? 1) > 0) {
            $banner += [
                'op' => 'pay_unpaid',
                'action' => (string)__('Pay now'),
                'summary' => $this->savedCardCharge($item),
            ];
        }
        return $banner;
    }

    /**
     * What a full plan card says, as Shopify's Settings cards do.
     *
     * The note under the price for each cadence, the trial pill and the checklist.
     *
     * @param array $plan The plan from GET /plans
     * @param array $card Setup's card for it
     * @param string $currency
     * @param int $trialDays
     * @param array $eligible
     * @param array $terms How the store buys (StoreBilling::terms())
     * @return array
     */
    private function cardWords(
        array $plan,
        array $card,
        string $currency,
        int $trialDays,
        array $eligible,
        array $terms
    ): array {
        $family = (string)$plan['family'];
        $free = $card['free'];
        $quota = $plan['quotas'][0] ?? [];
        $requests = (int)($quota['requests_per_month'] ?? 0);
        $extra = $quota['extra_block'] ?? null;

        $feats = [$family === 'qchat' ? (string)__('Includes QChat') : (string)__('Includes QSearch')];
        if ($family === 'qchat' && $requests === 0) {
            $feats[] = (string)__('Human agents only - no AI messages');
        } else {
            $feats[] = $family === 'qchat'
                ? (string)__('%1 AI messages / month', number_format($requests))
                : (string)__('%1 search requests / month', number_format($requests));
        }
        if (is_array($extra)) {
            $feats[] = (string)__(
                'Extra requests: %1 per %2',
                $this->money((float)$extra['price'], $currency),
                number_format((int)$extra['requests'])
            );
            if ($this->rate($extra, $family, $currency) !== '') {
                $feats[] = $this->rate($extra, $family, $currency);
            }
            $feats[] = (string)__('Unused extra requests carry over');
        } else {
            $feats[] = (string)__('No extra requests');
        }

        return [
            'note_month' => $free
                ? (string)__('Free forever - no card required')
                : ($terms['vat'] !== ''
                    ? (string)__('Billed monthly, plus %1% VAT', $terms['vat'])
                    : (string)__('Billed monthly')),
            'note_year' => $free
                ? (string)__('Free forever - no card required')
                : ($card['saving'] !== ''
                    ? (string)__('%1/mo billed monthly · save %2/yr', $card['monthly'], $card['saving'])
                    : (string)__('Billed yearly')),
            'trial' => !$free && $trialDays > 0 && ($eligible[$family] ?? true)
                ? (string)__('%1-day free trial', $trialDays)
                : '',
            'feats' => $feats,
            'topup' => !$free
                ? $this->topup($extra, $family, $currency, null, $terms['provider'] === 'keepz')
                : null,
        ];
    }

    /**
     * Automatic top-up's limits and words for a plan that sells blocks; null for one that does not.
     *
     * @param mixed $extra The quota's extra_block
     * @param string $family
     * @param string $currency
     * @param float|null $current The live plan's maximum, when it is on
     * @param bool $keepz Bought through Keepz: its own block size, VAT on top
     * @return array|null {min, max, default, min_text, max_text, rate, hint}
     */
    private function topup(
        $extra,
        string $family,
        string $currency,
        ?float $current = null,
        bool $keepz = false
    ): ?array {
        $price = is_array($extra) ? (float)($extra['price'] ?? 0) : 0.0;
        if ($price <= 0) {
            return null;
        }
        $default = $price * self::TOPUP_DEFAULT_BLOCKS;
        $size = (int)($extra['requests'] ?? 0);
        if ($keepz) {
            $price = round((float)($extra['rate'] ?? 0) * self::KEEPZ_BLOCK, 2);
            $size = self::KEEPZ_BLOCK;
            if ($price <= 0) {
                return null;
            }
        }
        $max = $price * ($keepz ? self::KEEPZ_MAX_BLOCKS : self::TOPUP_MAX_BLOCKS);
        $block = [number_format($size), $this->money($price, $currency)];
        return [
            'min' => $this->number($price),
            'max' => $this->number($max),
            'default' => $this->number($current ?? $default),
            'min_text' => $this->money($price, $currency),
            'max_text' => $this->money($max, $currency),
            'rate' => $this->rate($extra, $family, $currency),
            'hint' => $keepz
                ? (string)__(
                    'One block of %1 requests (%2 plus VAT) at a time, up to this much a month before VAT.',
                    ...$block
                )
                : (string)__('One block of %1 requests (%2) at a time, up to this much a month.', ...$block),
        ];
    }

    /**
     * The picker card's automatic top-up limits as data-at-* attributes; '' for a plan without.
     *
     * @param array|null $topup What topup() answered
     * @return string
     */
    public function topupAttributesHtml(?array $topup): string
    {
        if ($topup === null) {
            return '';
        }
        $html = '';
        foreach (['min', 'max', 'default', 'min_text', 'max_text', 'rate', 'hint'] as $key) {
            $html .= ' data-at-' . str_replace('_', '-', $key) . '="' . $this->escapeHtmlAttr($topup[$key]) . '"';
        }
        return $html;
    }

    /**
     * What one extra request costs: "$0.003 per search", "$0.012 per AI message"; '' when unknown.
     *
     * @param mixed $extra The quota's extra_block
     * @param string $family
     * @param string $currency
     * @return string
     */
    private function rate($extra, string $family, string $currency): string
    {
        $rate = is_array($extra) ? (float)($extra['rate'] ?? 0) : 0.0;
        if ($rate <= 0) {
            return '';
        }
        $digits = rtrim(number_format($rate, 4, '.', ''), '0');
        $digits = strlen(substr((string)strrchr($digits, '.'), 1)) < 2 ? number_format($rate, 2, '.', '') : $digits;
        $symbols = ['USD' => '$', 'EUR' => '€', 'GBP' => '£'];
        $amount = isset($symbols[$currency]) ? $symbols[$currency] . $digits : $currency . ' ' . $digits;
        return $family === 'qchat'
            ? (string)__('%1 per AI message', $amount)
            : (string)__('%1 per search', $amount);
    }

    /**
     * A dollar figure for an input: "45", "15.5".
     *
     * @param float $value
     * @return string
     */
    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * One live plan, in words, with the actions it allows.
     *
     * @param array $row {subscription, plan} from GET /subscriptions
     * @param array $cards Plan cards keyed by plan id
     * @param string $currency
     * @param array $terms How the store buys (StoreBilling::terms())
     * @param array $unpaid What StoreBilling::unpaid() answered
     * @return array
     */
    private function livePlan(array $row, array $cards, string $currency, array $terms, array $unpaid): array
    {
        $sub = $row['subscription'];
        $card = $cards[(string)($sub['plan_id'] ?? '')] ?? null;
        $status = (string)($sub['status'] ?? '');
        $channel = (string)($sub['channel'] ?? '');
        $paddle = $channel === 'paddle';
        $annual = ($sub['billing_cycle'] ?? '') === 'annual';
        $free = $card !== null && $card['free'];
        // Keepz sells a subscription (its own channel) or, where those are off, one month at a time
        // ('direct', which is also the free plan and a plan Quissly gave).
        $keepz = $channel === 'keepz' || ($channel === 'direct' && $terms['provider'] === 'keepz'
            && $card !== null && !$free && empty($sub['admin_granted']));
        $ends = $this->date((string)($sub['current_period_end'] ?? ''));
        $cancelling = !empty($sub['cancel_after_period_end']);
        $pending = $cards[(string)($sub['pending_plan_id'] ?? '')] ?? null;
        $extra = $card['raw']['quotas'][0]['extra_block'] ?? null;
        $id = (string)($sub['id'] ?? '');
        $family = (string)($row['plan']['family'] ?? ($card['family'] ?? ''));
        $budget = (float)($sub['overage_budget_usd'] ?? 0);
        $autoOn = !empty($sub['auto_refill_enabled']) && $budget > 0;

        $meta = [];
        if ($free) {
            $meta[] = (string)__('Free · no card needed');
        } elseif ($card !== null) {
            $meta[] = $annual
                ? (string)__('%1 / year', $card['annual_total'])
                : (string)__('%1 / month', $card['monthly']);
            if ($keepz && $terms['vat'] !== '') {
                $meta[] = (string)__('plus %1% VAT', $terms['vat']);
            }
        }
        if ($autoOn) {
            $meta[] = (string)__('auto top-up up to %1 a month', $this->money($budget, $currency));
        }
        if ($ends !== '' && !$free) {
            $meta[] = $cancelling
                ? (string)__('ends %1', $ends)
                : ($status === 'trial' ? (string)__('trial ends %1', $ends) : (string)__('renews %1', $ends));
        }

        $banners = [];
        if ($status === 'trial' && !$cancelling) {
            $banners[] = ['tone' => 'info', 'text' => (string)__(
                'You are in a free trial. Charges begin when it ends, on %1.',
                $ends
            )];
        }
        if ($status === 'past_due' && $keepz) {
            $banners[] = $this->unpaidBanner($unpaid[$id] ?? null);
        } elseif ($status === 'past_due') {
            $banners[] = ['tone' => 'critical', 'text' => (string)__(
                'Your last payment failed. Update your card to keep the plan.'
            ), 'op' => 'payment_method', 'action' => (string)__('Update card')];
        }
        if ($cancelling && $keepz) {
            // Keepz ends a subscription for good, so there is no cancel to undo.
            $banners[] = ['tone' => 'warning', 'text' => (string)__(
                'Your plan ends on %1. Nothing more is charged. You can choose a plan again after that.',
                $ends
            )];
        } elseif ($cancelling) {
            $banners[] = ['tone' => 'warning', 'text' => (string)__(
                'Your plan ends on %1. Nothing more is charged.',
                $ends
            ), 'op' => 'resume', 'action' => (string)__('Keep my plan')];
        }
        if ($pending !== null) {
            $banners[] = ['tone' => 'info', 'text' => (string)__(
                'Your plan changes to %1 on %2. You keep your current plan until then.',
                $pending['name'],
                $ends
            )] + ($keepz ? [] : ['op' => 'abort', 'action' => (string)__('Undo the change')]);
        }
        $promo = (string)($sub['promo_code'] ?? '');
        if ($promo !== '' && ($sub['promo_discount_amount'] ?? null) !== null) {
            $banners[] = ['tone' => 'success', 'text' => (string)__(
                'Promo %1: %2 off each payment.',
                $promo,
                $this->money((float)$sub['promo_discount_amount'], $currency)
            )];
        }

        return [
            'id' => $id,
            'name' => $card['name'] ?? $this->planName(
                (string)($row['plan']['family'] ?? ''),
                (string)($row['plan']['tier'] ?? ''),
                (string)($row['plan']['name'] ?? '')
            ),
            'plan_id' => (string)($sub['plan_id'] ?? ''),
            'status_label' => [
                'trial' => (string)__('Trial'),
                'active' => (string)__('Active'),
                'past_due' => (string)__('Payment failed'),
            ][$status] ?? ucfirst($status),
            'chip' => ['trial' => 'running', 'active' => 'done'][$status] ?? 'failed',
            'meta' => implode(' · ', $meta),
            'banners' => $banners,
            'period_end' => (string)($sub['current_period_end'] ?? ''),
            'pays_on_page' => $keepz,
            'can_change' => ($paddle || $channel === 'keepz') && $pending === null && !$cancelling
                && $status !== 'past_due',
            'can_upgrade_free' => !$paddle && !$keepz,
            'can_cancel' => ($paddle || $keepz) && !$cancelling,
            'can_card' => $paddle,
            'can_topup' => ($paddle || $keepz) && is_array($extra) && $status === 'active',
            // On a trial, active or past-due plan (Keepz: active only); never bought for one set to cancel.
            'can_auto_topup' => ($paddle || ($keepz && $status === 'active')) && is_array($extra)
                && in_array($status, ['trial', 'active', 'past_due'], true) && !$cancelling,
            'auto_topup' => [
                'on' => $autoOn,
                'label' => $autoOn
                    ? (string)__('Automatic top-up: up to %1 a month.', $this->money($budget, $currency))
                    : (string)__('Automatic top-up is off.'),
            ] + ($this->topup($extra, $family, $currency, $autoOn ? $budget : null, $keepz) ?? []),
            'can_refund' => ($paddle || $keepz) && in_array($status, ['active', 'past_due'], true),
            'extra' => is_array($extra) ? [
                'price' => $this->money((float)$extra['price'], $currency),
                'requests' => number_format((int)$extra['requests']),
                'label' => (string)__(
                    'Buy %1 more for %2',
                    number_format((int)$extra['requests']),
                    $this->money((float)$extra['price'], $currency)
                ),
            ] : null,
        ];
    }

    /**
     * One usage meter, as Shopify's UsageMeter draws it; null when it could not be read.
     *
     * @param int $websiteId
     * @param string $subscriptionId
     * @param string $label
     * @return array|null
     */
    private function usage(int $websiteId, string $subscriptionId, string $label): ?array
    {
        $usage = $subscriptionId === '' ? null : $this->billing->usage($websiteId, $subscriptionId);
        $service = $usage['services'][0] ?? null;
        if (!is_array($service)) {
            return null;
        }
        $limit = (int)($service['limit'] ?? 0);
        // granted is the plan's requests plus any bought this period.
        $granted = max($limit, (int)($service['granted'] ?? $limit));
        $used = (int)($service['used'] ?? 0);
        $remaining = (int)($service['remaining'] ?? max(0, $granted - $used));
        $pct = $granted > 0 ? min(100, $used / $granted * 100) : 0;
        $over = $granted > 0 && $remaining <= 0;
        $near = !$over && $granted > 0 && $pct >= 80;
        return [
            'label' => $label,
            'used' => number_format($used),
            'used_raw' => $used,
            'of' => $granted > 0 ? number_format($granted) : '',
            'of_raw' => $granted,
            'left' => $granted > 0 ? (string)__('%1 left', number_format($remaining)) : '',
            'out' => $remaining <= 0,
            'pct' => round($pct, 1),
            'tone' => $over ? 'is-over' : ($near ? 'is-near' : ''),
            'note' => $over
                ? (string)__('This month\'s requests are used up. Buy extra requests to keep answering.')
                : ($near ? (string)__('Approaching your included requests for this period.') : ''),
            'extra' => max(0, $granted - $limit),
            'from' => (string)($service['period_start'] ?? ''),
        ];
    }

    /**
     * "Current window: 2 Oct → 2 Nov", when the plans agree on one; '' otherwise.
     *
     * @param array $windows [period start, period end] per plan
     * @return string
     */
    private function window(array $windows): string
    {
        $windows = array_unique(array_map(static fn (array $w) => implode('|', $w), $windows));
        if (count($windows) !== 1) {
            return '';
        }
        [$from, $to] = explode('|', reset($windows));
        $from = $this->date($from, 'j M');
        $to = $this->date($to, 'j M');
        return $from !== '' && $to !== '' ? (string)__('Current window: %1 → %2', $from, $to) : '';
    }

    /**
     * The store's last invoices, newest first; null when they could not be read.
     *
     * @param int $websiteId
     * @return array|null
     */
    private function invoices(int $websiteId): ?array
    {
        $list = $this->billing->invoices($websiteId);
        if ($list === null) {
            return null;
        }
        $rows = [];
        foreach ($list['invoices'] as $invoice) {
            // A payment through Keepz has our own invoice page; its VAT is kept beside the price.
            $charged = (float)($invoice['amount_charged'] ?? 0);
            $channel = (string)($invoice['channel'] ?? '');
            $keepz = in_array($channel, ['keepz', 'direct'], true) && $charged !== 0.0;
            $rows[] = [
                'id' => (string)($invoice['id'] ?? ''),
                'date' => $this->date((string)($invoice['issued_at'] ?? $invoice['period_start'] ?? '')),
                'period' => (string)__(
                    '%1 - %2',
                    $this->date((string)($invoice['period_start'] ?? '')),
                    $this->date((string)($invoice['period_end'] ?? ''))
                ),
                'amount' => $this->money(
                    $charged + ($keepz ? (float)($invoice['tax_amount'] ?? 0) : 0.0),
                    (string)($invoice['currency'] ?? 'USD')
                ),
                'status' => ucfirst(str_replace('_', ' ', (string)($invoice['status'] ?? ''))),
                'pdf' => $channel === 'paddle' || $keepz,
                'open' => $keepz ? (string)__('View') : (string)__('PDF'),
            ];
        }
        return $rows;
    }

    /**
     * A date as the admin reads it ("2 Nov 2026"), '' when there is none.
     *
     * @param string $iso
     * @param string $format
     * @return string
     */
    public function date(string $iso, string $format = 'j M Y'): string
    {
        if ($iso === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($iso))->format($format);
        } catch (\Exception $e) {
            return '';
        }
    }
}

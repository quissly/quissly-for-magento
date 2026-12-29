<?php
/**
 * Copyright © Quissly. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Quissly\Search\Controller\Adminhtml\Billing;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Quissly\Search\Model\Api\StoreBilling;
use Quissly\Search\Model\Connect\Onboarding;
use Quissly\Search\Model\Connect\PlanGate;

/**
 * Every Billing action, against Quissly's store billing API.
 *
 * The page posts op= plus the subscription (or invoice) id; previews come back already in
 * words, so billing.js carries no prices or dates of its own. Quissly checks the id belongs to
 * this store (another store's answers 404). Completed changes flash a message for the reload.
 */
class Manage extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Quissly_Search::billing';

    /** Refund refusals a person can still look at (POST /refund-claim); others need no claim. */
    public const CLAIMABLE = ['used', 'too_old', 'carried_extras', 'unpaid', 'ended', 'review'];

    /** A refund claim's length, as Quissly accepts it. */
    public const CLAIM_MIN = 10;
    public const CLAIM_MAX = 4000;

    /**
     * @param Action\Context $context
     * @param Onboarding $onboarding
     * @param StoreBilling $billing
     * @param JsonFactory $jsonFactory
     * @param PlanGate $planGate
     */
    public function __construct(
        Action\Context $context,
        private readonly Onboarding $onboarding,
        private readonly StoreBilling $billing,
        private readonly JsonFactory $jsonFactory,
        private readonly PlanGate $planGate
    ) {
        parent::__construct($context);
    }

    /**
     * Run one billing action.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $request = $this->getRequest();
        $websiteId = $this->onboarding->websiteId();
        $op = (string)$request->getParam('op');
        $id = (string)$request->getParam('id');
        $planId = (string)$request->getParam('plan_id');
        $family = (string)$request->getParam('family');
        // A plan paid through Keepz: the page opens what it changes or buys on Keepz's own page.
        $pay = (bool)$request->getParam('pay');
        $links = $pay ? ['pay_links' => true] : [];

        switch ($op) {
            case 'checkout':
                $checkout = $this->billing->checkout(
                    $websiteId,
                    (string)$request->getParam('plan_id'),
                    (string)$request->getParam('billing_cycle'),
                    max(0.0, (float)$request->getParam('auto_topup_max_usd'))
                );
                if ($checkout['ok'] && $checkout['kind'] === 'free_activated') {
                    $this->messageManager->addSuccessMessage(__('The free plan is on.'));
                    return $this->answer(['ok' => true, 'done' => true]);
                }
                return $this->answer($checkout['ok']
                    ? ['ok' => true, 'pay_url' => $checkout['pay_url']]
                    : ['ok' => false, 'message' => $checkout['message']]);

            case 'check':
                $subscriptions = $this->billing->subscriptions($websiteId);
                $this->planGate->remember((int)$websiteId, $subscriptions, time());
                $before = $request->getParam('invoices');
                $notice = $subscriptions === null ? null : (is_numeric($before)
                    ? $this->extrasPaid($websiteId, (int)$before)
                    : $this->planPaid($subscriptions, $family, $planId));
                if ($notice !== null) {
                    $this->messageManager->addSuccessMessage($notice);
                }
                return $this->answer(['ok' => true, 'active' => $notice !== null]);

            case 'change_preview':
                $result = $this->billing->manage($websiteId, $op, $id, ['plan_id' => $planId]);
                return $this->answer($result['ok']
                    ? [
                        'ok' => true,
                        'summary' => $pay
                            ? $this->changeOnPage($result['data'])
                            : $this->changeSummary($result['data']),
                        'confirm' => (string)($pay ? __('Continue to payment') : __('Change plan')),
                    ]
                    : ['ok' => false, 'message' => $result['message']]);

            case 'change':
                $result = $this->billing->manage($websiteId, $op, $id, ['plan_id' => $planId] + $links);
                if ($result['ok'] && isset($result['data']['pay_url'])) {
                    return $this->answer([
                        'ok' => true,
                        'pay_url' => (string)$result['data']['pay_url'],
                        'check' => ['op' => 'check', 'family' => $family, 'plan_id' => $planId],
                    ]);
                }
                if ($result['ok']) {
                    $this->messageManager->addSuccessMessage($this->changeDone($result['data']));
                }
                return $this->done($result);

            case 'topup_preview':
                $result = $this->billing->manage($websiteId, $op, $id);
                $data = $result['data'];
                return $this->answer($result['ok']
                    ? [
                        'ok' => true,
                        'confirm' => (string)($pay ? __('Continue to payment') : __('Buy now')),
                        'summary' => $this->topupSummary($data, $pay),
                    ]
                    : ['ok' => false, 'message' => $result['message']]);

            case 'topup':
                // Counted before paying, so the page can tell when this payment is in.
                $before = $pay ? ($this->billing->invoices($websiteId, 1)['total'] ?? null) : null;
                if ($pay && $before === null) {
                    return $this->answer(['ok' => false, 'message' => $this->billing->message(0, '')]);
                }
                $result = $this->billing->manage($websiteId, $op, $id, [
                    'idempotency_key' => (string)$request->getParam('idempotency_key'),
                ] + $links);
                if ($result['ok'] && isset($result['data']['pay_url'])) {
                    return $this->answer([
                        'ok' => true,
                        'pay_url' => (string)$result['data']['pay_url'],
                        'check' => ['op' => 'check', 'invoices' => (int)$before],
                    ]);
                }
                if ($result['ok']) {
                    $this->messageManager->addSuccessMessage(($result['data']['kind'] ?? '') === 'processing'
                        ? __('Payment is being confirmed; the extra requests are added as soon as it lands.')
                        : __('%1 extra requests added.', number_format((int)($result['data']['requests'] ?? 0))));
                }
                return $this->done($result);

            case 'cancel':
            case 'resume':
            case 'abort':
                $result = $this->billing->manage($websiteId, $op, $id);
                if ($result['ok']) {
                    $this->messageManager->addSuccessMessage([
                        'cancel' => __('Your plan is cancelled and ends at the end of the paid period.'),
                        'resume' => __('Your plan continues.'),
                        'abort' => __('The scheduled change is undone.'),
                    ][$op]);
                }
                return $this->done($result);

            case 'pay_unpaid':
            case 'restart':
                return $this->unpaidMonth($this->billing->manage($websiteId, $op, $id));

            case 'auto_topup':
                $max = max(0.0, round((float)$request->getParam('max_usd'), 2));
                $result = $this->billing->manage($websiteId, $op, $id, ['max_usd' => $max]);
                if ($result['ok']) {
                    $this->messageManager->addSuccessMessage($max > 0
                        ? __('Automatic top-up is on: up to %1 a month.', $this->amount($max, 'USD'))
                        : __('Automatic top-up is off.'));
                }
                return $this->done($result);

            case 'refund_preview':
                $result = $this->billing->manage($websiteId, $op, $id);
                $data = $result['data'];
                $reason = (string)($data['reason'] ?? '');
                return $this->answer($result['ok']
                    ? [
                        'ok' => true,
                        'eligible' => !empty($data['eligible']),
                        'claim' => empty($data['eligible']) && in_array($reason, self::CLAIMABLE, true),
                        'summary' => $this->refundSummary($data),
                    ]
                    : ['ok' => false, 'message' => $result['message']]);

            case 'refund':
                $result = $this->billing->manage($websiteId, $op, $id);
                if ($result['ok']) {
                    $data = $result['data'];
                    $amount = $this->amount($data['amount'] ?? 0, (string)($data['currency'] ?? 'USD'));
                    $this->messageManager->addSuccessMessage(!empty($data['ends_plan'])
                        ? __(
                            'Refund requested: %1 goes back to your card within a few days. The plan has ended.',
                            $amount
                        )
                        : __(
                            'Refund requested: %1 goes back to your card within a few days. The extra requests '
                            . 'it paid for were removed.',
                            $amount
                        ));
                }
                return $this->done($result);

            case 'refund_claim':
                $reason = trim((string)$request->getParam('reason'));
                $length = mb_strlen($reason);
                if ($length < self::CLAIM_MIN || $length > self::CLAIM_MAX) {
                    return $this->answer(['ok' => false, 'message' => (string)__(
                        'Tell us what happened in %1 to %2 characters.',
                        self::CLAIM_MIN,
                        self::CLAIM_MAX
                    )]);
                }
                $result = $this->billing->manage($websiteId, $op, $id, ['reason' => $reason]);
                if ($result['ok']) {
                    $this->messageManager->addSuccessMessage(__(
                        'Your refund request was sent (ticket %1). A person replies within %2 business days.',
                        (string)($result['data']['ticket_number'] ?? $result['data']['ticket_id'] ?? ''),
                        (int)($result['data']['reply_within_business_days'] ?? 3)
                    ));
                }
                return $this->done($result);

            case 'payment_method':
            case 'invoice_pdf':
                $result = $this->billing->manage($websiteId, $op, $id);
                $url = (string)($result['data']['url'] ?? $result['data']['pay_url'] ?? '');
                return $this->answer($result['ok']
                    ? ['ok' => true, 'url' => $url]
                    : ['ok' => false, 'message' => $result['message']]);
        }

        return $this->answer(['ok' => false, 'message' => (string)__('Unknown request.')]);
    }

    /**
     * What to say once the extra requests paid on a page are in; null while they are not.
     *
     * @param int $websiteId
     * @param int $before How many invoices there were before paying: the payment is the one more
     * @return \Magento\Framework\Phrase|null
     */
    private function extrasPaid(int $websiteId, int $before): ?\Magento\Framework\Phrase
    {
        return (int)($this->billing->invoices($websiteId, 1)['total'] ?? 0) > $before
            ? __('Payment received - your extra requests are added.')
            : null;
    }

    /**
     * What to say once the plan being paid is on; null while it is not.
     *
     * @param array $subscriptions What StoreBilling::subscriptions() answered
     * @param string $family
     * @param string $planId The plan being changed to; '' when one is started
     * @return \Magento\Framework\Phrase|null
     */
    private function planPaid(array $subscriptions, string $family, string $planId): ?\Magento\Framework\Phrase
    {
        $sub = $this->billing->livePlans($subscriptions)[$family]['subscription'] ?? null;
        if ($sub === null) {
            return null;
        }
        if ($planId === '') {
            return __('Payment received - your plan is on.');
        }
        // A plan change: done when the plan is the new one, or is set to become it.
        if ((string)($sub['pending_plan_id'] ?? '') === $planId) {
            return $this->changeDone(['kind' => 'scheduled', 'subscription' => $sub]);
        }
        return (string)($sub['plan_id'] ?? '') === $planId ? $this->changeDone([]) : null;
    }

    /**
     * What paying an unpaid Keepz month came to.
     *
     * @param array $result status: paid | declined | processing | cancelled, or PAID | FAILED | PROCESSING
     * @return Json
     */
    private function unpaidMonth(array $result): Json
    {
        $status = strtolower((string)($result['data']['status'] ?? ''));
        if ($result['ok'] && in_array($status, ['declined', 'failed'], true)) {
            return $this->answer(['ok' => false, 'message' => (string)__(
                'The card was declined and nothing was charged. Add money to it and try again.'
            )]);
        }
        if ($result['ok']) {
            $this->messageManager->addSuccessMessage([
                'paid' => __('Payment received. Your plan continues.'),
                'cancelled' => __('The card was declined on the last attempt, so the plan has ended.'),
            ][$status] ?? __('Payment is being confirmed. Reload this page in a minute.'));
        }
        return $this->done($result);
    }

    /**
     * What a plan change through Keepz does, before the merchant goes to its page.
     *
     * @param array $preview {kind, charge_now, monthly, currency, effective_at}, VAT included
     * @return string
     */
    private function changeOnPage(array $preview): string
    {
        $currency = (string)($preview['currency'] ?? 'USD');
        $monthly = $this->amount($preview['monthly'] ?? 0, $currency);
        $when = $this->day((string)($preview['effective_at'] ?? ''));
        return ($preview['kind'] ?? '') === 'upgrade'
            ? (string)__(
                'You enter your card on the page that opens. %1 is charged for the rest of this period and the new '
                . 'plan starts at once, then %2 a month from %3. VAT is included.',
                $this->amount($preview['charge_now'] ?? 0, $currency),
                $monthly,
                $when
            )
            : (string)__(
                'You confirm your card on the page that opens; nothing is charged now. Your plan changes on %1 and '
                . 'costs %2 a month from then, VAT included.',
                $when,
                $monthly
            );
    }

    /**
     * What one block of extra requests costs, before it is bought.
     *
     * @param array $data {requests, charge_now, currency}
     * @param bool $pay Paid on a page that opens (Keepz) rather than with the saved card
     * @return string
     */
    private function topupSummary(array $data, bool $pay): string
    {
        $count = number_format((int)($data['requests'] ?? 0));
        $amount = $this->amount($data['charge_now'] ?? 0, (string)($data['currency'] ?? 'USD'));
        return $pay
            ? (string)__(
                '%1 extra requests for %2, VAT included. You pay on the page that opens. They carry over to next '
                . 'month while the plan continues.',
                $count,
                $amount
            )
            : (string)__(
                '%1 extra requests for %2, charged to your saved card now. They carry over to next '
                . 'month while the plan continues.',
                $count,
                $amount
            );
    }

    /**
     * What a plan change does, before it is made.
     *
     * @param array $preview {kind, charge_now, currency, effective_at}
     * @return string
     */
    private function changeSummary(array $preview): string
    {
        $when = $this->day((string)($preview['effective_at'] ?? ''));
        switch ((string)($preview['kind'] ?? '')) {
            case 'upgrade':
                return (string)__(
                    '%1 is charged to your saved card now (the rest of this period), and the new plan starts at once.',
                    $this->amount($preview['charge_now'] ?? 0, (string)($preview['currency'] ?? 'USD'))
                );
            case 'downgrade':
                return (string)__('Nothing is charged or refunded. Your plan changes on %1.', $when);
            case 'trial_swap':
                return (string)__('Free during your trial. The plan changes now.');
        }
        return (string)__('Your plan changes.');
    }

    /**
     * What a refund would do now, or why it cannot be made automatically.
     *
     * Quissly's preview carries the sentence itself (amount and what ends); the claim's offer is
     * added when a person can still look at it.
     *
     * @param array $preview {eligible, reason, message, amount, currency, ends_plan}
     * @return string
     */
    private function refundSummary(array $preview): string
    {
        $message = trim((string)($preview['message'] ?? ''));
        if (!empty($preview['eligible'])) {
            return $message !== '' ? $message : (string)__(
                '%1 goes back to your card.',
                $this->amount($preview['amount'] ?? 0, (string)($preview['currency'] ?? 'USD'))
            );
        }
        if (($preview['reason'] ?? '') === 'review') {
            return (string)__(
                'A person reviews refunds of this payment. Tell us what happened, and we reply within 3 business days.'
            );
        }
        if (in_array((string)($preview['reason'] ?? ''), self::CLAIMABLE, true)) {
            return trim($message . ' ' . (string)__(
                'You can still ask for a refund: tell us what happened, and a person replies within 3 business days.'
            ));
        }
        return $message !== '' ? $message : (string)__('This plan cannot be refunded.');
    }

    /**
     * What a plan change did.
     *
     * @param array $result {kind, subscription}
     * @return \Magento\Framework\Phrase
     */
    private function changeDone(array $result): \Magento\Framework\Phrase
    {
        switch ((string)($result['kind'] ?? '')) {
            case 'scheduled':
                return __(
                    'Your plan changes on %1.',
                    $this->day((string)($result['subscription']['current_period_end'] ?? ''))
                );
            case 'processing':
                return __('Payment is being confirmed; your new plan starts as soon as it lands.');
        }
        return __('Your plan has changed.');
    }

    /**
     * "$50.00".
     *
     * @param mixed $value
     * @param string $currency
     * @return string
     */
    private function amount($value, string $currency): string
    {
        $symbols = ['USD' => '$', 'EUR' => '€', 'GBP' => '£'];
        $number = number_format((float)$value, 2);
        return isset($symbols[$currency]) ? $symbols[$currency] . $number : $currency . ' ' . $number;
    }

    /**
     * "2 Nov 2026".
     *
     * @param string $iso
     * @return string
     */
    private function day(string $iso): string
    {
        try {
            return $iso === '' ? '' : (new \DateTimeImmutable($iso))->format('j M Y');
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * The answer to an op that is finished once it succeeds.
     *
     * @param array $result What StoreBilling::manage() answered
     * @return Json
     */
    private function done(array $result): Json
    {
        return $this->answer($result['ok']
            ? ['ok' => true, 'done' => true]
            : ['ok' => false, 'message' => $result['message']]);
    }

    /**
     * The JSON answer.
     *
     * @param array $data
     * @return Json
     */
    private function answer(array $data): Json
    {
        return $this->jsonFactory->create()->setData($data);
    }
}

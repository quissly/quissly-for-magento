<?php
/**
 * Copyright © Quissly. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Quissly\Search\Block\Adminhtml;

use Laminas\Uri\UriFactory;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\StoreManagerInterface;
use Quissly\Search\Model\Api\StoreBilling;
use Quissly\Search\Model\Config\Settings;
use Quissly\Search\Model\Connect\Onboarding;
use Quissly\Search\Model\Connect\PlanGate;
use Quissly\Search\Model\Connect\SetupInput;
use Quissly\Search\Model\Connect\StoreFacts;

/**
 * Quissly Setup: what the onboarding page shows.
 *
 * Plan figures are formatted here, in PHP, so every word on the page goes
 * through Magento's translations and the shared script stays free of them.
 */
class Setup extends Template
{
    /** Where a store asks for an invoice. */
    public const CONTACT = 'info@quissly.com';

    /** @var array|null|false Plan view, built once per request; false = not built yet */
    private $planView = false;

    /** @var string|null Description draft, built once per request */
    private ?string $description = null;

    /**
     * @param Context $context
     * @param Onboarding $onboarding
     * @param StoreBilling $billing
     * @param Settings $settings
     * @param StoreManagerInterface $storeManager
     * @param AuthSession $authSession
     * @param Json $json
     * @param StoreFacts $storeFacts
     * @param SetupInput $input
     * @param PlanGate $planGate
     * @param array $data
     */
    public function __construct(
        Context $context,
        protected readonly Onboarding $onboarding,
        protected readonly StoreBilling $billing,
        private readonly Settings $settings,
        private readonly StoreManagerInterface $storeManager,
        private readonly AuthSession $authSession,
        protected readonly Json $json,
        private readonly StoreFacts $storeFacts,
        private readonly SetupInput $input,
        protected readonly PlanGate $planGate,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * The step the store is on.
     *
     * @return string
     */
    public function step(): string
    {
        return $this->onboarding->step();
    }

    /**
     * The page's script configuration, as JSON for data-config.
     *
     * @return string
     */
    public function configJson(): string
    {
        $step = $this->step();
        return (string)$this->json->serialize([
            'step' => $step,
            'reached' => $step,
            // The plan is chosen: its step is closed until setup is finished (Billing changes it).
            'planLocked' => $this->isPlanLocked(),
            'reload' => $this->getUrl('quissly/setup/index'),
            'csrf' => ['form_key' => $this->getFormKey()],
            'endpoints' => [
                'connect' => ['url' => $this->getUrl('quissly/connect/index'), 'params' => (object)[]],
                // The email code step 1 asks Quissly for: the same controller, step=send_code.
                'send_code' => ['url' => $this->getUrl('quissly/connect/index'), 'params' => ['step' => 'send_code']],
                'plan' => ['url' => $this->getUrl('quissly/setup/plan'), 'params' => (object)[]],
                'status' => ['url' => $this->getUrl('quissly/setup/status'), 'params' => (object)[]],
                'finish' => ['url' => $this->getUrl('quissly/setup/finish'), 'params' => (object)[]],
            ],
            'text' => [
                'connecting' => (string)__('Creating your Quissly account...'),
                'saving' => (string)__('Saving...'),
                'goingLive' => (string)__('Finishing...'),
                'pickPlan' => (string)__('Pick a plan to continue'),
                'invoiceNote' => (string)__('paid by invoice, no card needed now'),
                'saveYear' => (string)__('Save %1/yr'),
                'saveDefault' => ($this->planView()['discount_pct'] ?? 0) > 0
                    ? (string)__('Save %1%', $this->planView()['discount_pct'])
                    : '',
                'payTimeout' => (string)__(
                    'We have not seen the payment yet. Finish it in the other tab, then press "I have paid".'
                ),
                'payNotYet' => (string)__('Payment not received yet.'),
                'error' => (string)__('Could not reach the server. Try again in a minute.'),
                // A status check the site's own security refused ([status]), and the cron line's lead-in.
                'blocked' => (string)__(
                    'Your site\'s security refused this page\'s request (HTTP [status]), so this status has '
                    . 'stopped. Reload the page. If this keeps happening, let your admin address through in '
                    . 'Cloudflare or your hosting firewall.'
                ),
                'cronMissing' => (string)__(
                    'Magento\'s cron is not running, so your products are not being sent to Quissly. '
                    . 'Add this line to the server\'s crontab:'
                ),
                'compare' => (string)__('Compare all features'),
                'compareBack' => (string)__('← Back to plan cards'),
                'emailRequired' => (string)__('Email is required.'),
                'emailInvalid' => (string)__('Enter a valid email address, like name@example.com.'),
                'emailTooLong' => (string)__('Email address is too long.'),
                'emailPublic' => (string)__('Use an address on a real, public domain.'),
                'nameInvalid' => (string)__('Use only letters, numbers, spaces and hyphens.'),
                // Why Save is disabled, in the bar beside it: the first problem only.
                'blockers' => [
                    'emailMissing' => (string)__('Add an email to continue.'),
                    'emailInvalid' => (string)__('Fix the email to continue.'),
                    'nameMissing' => (string)__('Add your store name to continue.'),
                    'nameInvalid' => (string)__('Fix the store name to continue.'),
                    'sellMissing' => (string)__('Add what you sell to continue.'),
                    'codeNotSent' => (string)__('Confirm the email with a code to continue.'),
                    'codeMissing' => (string)__('Enter the 6-digit code from your email to continue.'),
                    'none' => (string)__('Nothing is charged yet.'),
                ],
                // The emailed code under the email field ([email] is the address).
                'verify' => [
                    'intro' => (string)__('We\'ll email a 6-digit code to [email] to confirm it\'s yours.'),
                    'sent' => (string)__('We sent a 6-digit code to [email]. It expires in 10 minutes.'),
                    'label' => (string)__('Verification code'),
                    'send' => (string)__('Send code'),
                    'resend' => (string)__('Send a new code'),
                    'sending' => (string)__('Sending…'),
                ],
                'chipWorking' => (string)__('Setting up...'),
                'chipReady' => (string)__('Ready'),
                'states' => [
                    'done' => (string)__('Done'),
                    'running' => (string)__('Running'),
                    'pending' => (string)__('Pending'),
                    'failed' => (string)__('Failed'),
                ],
                // Go live, by phase: the one sentence on what is left, the account setup card's
                // words, and the note beside Finish.
                'intro' => [
                    'building' => (string)__(
                        'We\'re setting up your account - usually about a minute. '
                        . 'Then your products are sent to Quissly.'
                    ),
                    'importing' => (string)__(
                        'Your products are on their way to Quissly. Finish Setup unlocks once they\'re in.'
                    ),
                    'failed' => (string)__(
                        'One thing left: your products didn\'t reach Quissly. Start the import again under '
                        . 'Account setup, or do this later.'
                    ),
                    'ready' => (string)__(
                        'Everything is ready. Finish setup to switch Quissly on and open your dashboard.'
                    ),
                ],
                'body' => [
                    'building' => (string)__(
                        'We do this part for you - nothing to click. This page updates by itself.'
                    ),
                    'built' => (string)__('All done. Here\'s what we set up for your store.'),
                ],
                'note' => [
                    'building' => (string)__('Finish unlocks when account setup completes.'),
                    'waiting' => (string)__('Not ready yet? Do this later and turn Quissly on from Configuration.'),
                    'ready' => (string)__('All set - finish setup to open your dashboard.'),
                ],
            ],
        ]);
    }

    /**
     * Whether the plan is chosen and its step closed until setup is finished.
     *
     * @return bool
     */
    public function isPlanLocked(): bool
    {
        return $this->step() === 'golive' && $this->onboarding->isPlanLocked();
    }

    /**
     * The chosen plan's products (qsearch, qchat); none = not known, counted as search.
     *
     * @return string[]
     */
    public function services(): array
    {
        return $this->onboarding->services();
    }

    /**
     * The Quissly wordmark, cream on ink, for the brand strip.
     *
     * @return string
     */
    public function logoUrl(): string
    {
        return $this->getViewFileUrl('Quissly_Search::images/quissly-wordmark.svg');
    }

    /**
     * The signed-in admin's email, the account's suggested address.
     *
     * @return string
     */
    public function adminEmail(): string
    {
        $user = $this->authSession->getUser();
        return $user === null ? '' : (string)$user->getEmail();
    }

    /**
     * The store's trading name as a workspace name the form accepts (the Shopify app's suggestion).
     *
     * @return string
     */
    public function storeName(): string
    {
        return $this->input->suggestName($this->settings->storeDisplayName($this->onboarding->websiteId()));
    }

    /**
     * The data-* attributes the script reads off a plan, for a card and its comparison column alike.
     *
     * @param array $card
     * @return string Escaped attribute markup
     */
    public function planAttributes(array $card): string
    {
        $attributes = [
            'data-plan-id' => $card['id'],
            'data-family' => $card['family'],
            'data-free' => $card['free'] ? '1' : '0',
            'data-saving' => $card['saving'],
            'data-cta' => $card['cta'],
            'data-note-monthly' => $card['note_monthly'],
            'data-note-annual' => $card['note_annual'],
        ];
        $html = 'data-q-plan role="radio" tabindex="-1" aria-checked="false" aria-disabled="'
            . ($card['disabled'] ? 'true' : 'false') . '"';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . $name . '="' . $this->_escaper->escapeHtmlAttr((string)$value) . '"';
        }
        return $html;
    }

    /**
     * The workspace description, drafted from the store's own facts (the Shopify app's draft).
     *
     * @return string
     */
    public function description(): string
    {
        if ($this->description === null) {
            $this->description = $this->storeFacts->description($this->onboarding->websiteId());
        }
        return $this->description;
    }

    /**
     * The storefront host Quissly registers the account against.
     *
     * @return string
     */
    public function domain(): string
    {
        try {
            $store = $this->storeManager->getDefaultStoreView();
            return $store === null ? '' : (string)UriFactory::factory((string)$store->getBaseUrl())->getHost();
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * The email the store was connected with.
     *
     * @return string
     */
    public function accountEmail(): string
    {
        return (string)$this->settings->accountEmail($this->onboarding->websiteId());
    }

    /**
     * Everything the plan step shows; null when Quissly's plans could not be loaded.
     *
     * @return array{card: bool, families: array<string, array>, current: array|null,
     *               annual: bool, discount_pct: int}|null
     */
    public function planView(): ?array
    {
        if ($this->planView !== false) {
            return $this->planView;
        }
        $this->planView = null;
        if (!$this->onboarding->isConnected()) {
            return null;
        }
        $websiteId = $this->onboarding->websiteId();
        $plans = $this->billing->plans($websiteId);
        if ($plans === null) {
            return null;
        }
        $subscriptions = $this->billing->subscriptions($websiteId);
        $this->planGate->remember((int)$websiteId, $subscriptions, time());
        $trialEligible = is_array($subscriptions['trial_eligible'] ?? null) ? $subscriptions['trial_eligible'] : [];
        $live = $subscriptions === null ? [] : $this->billing->livePlans($subscriptions);
        $currency = (string)($plans['currency'] ?? 'USD');
        $trialDays = (int)($plans['trial_days'] ?? 0);
        $terms = $this->billing->terms($plans, $subscriptions);
        // A trial starts at a card checkout; an invoiced plan is switched on by hand, so none is promised.
        $trialDays = $terms['open'] ? $trialDays : 0;

        $families = ['qsearch' => [], 'qchat' => []];
        foreach ($plans['plans'] as $plan) {
            $family = (string)($plan['family'] ?? '');
            if (!isset($families[$family])) {
                continue;
            }
            $families[$family][] = $this->card(
                $plan,
                $currency,
                $trialDays,
                true, // Any plan can be paid by invoice.
                $trialEligible,
                $terms['vat']
            );
        }
        foreach ($families as $family => $cards) {
            usort($cards, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
            $families[$family] = $cards;
        }
        // Custom plans may cover one product only: the other has nothing to offer.
        $families = array_filter($families);

        $current = null;
        foreach ($live as $row) {
            $current = [
                'name' => $this->planName(
                    (string)($row['plan']['family'] ?? ''),
                    (string)($row['plan']['tier'] ?? ''),
                    (string)($row['plan']['name'] ?? '')
                ),
                'status' => (string)($row['subscription']['status'] ?? ''),
            ];
            break;
        }

        $this->planView = [
            'card' => $terms['open'],
            'families' => $families,
            'current' => $current,
            'annual' => $terms['annual'],
            'discount_pct' => $terms['annual'] ? (int)($plans['plans'][0]['annual_discount_pct'] ?? 0) : 0,
        ];
        return $this->planView;
    }

    /**
     * One plan card, every figure already in words.
     *
     * @param array $plan
     * @param string $currency
     * @param int $trialDays
     * @param bool $open
     * @param array $trialEligible
     * @param string $vat VAT added to every price, in percent; '' for none
     * @return array
     */
    protected function card(
        array $plan,
        string $currency,
        int $trialDays,
        bool $open,
        array $trialEligible,
        string $vat = ''
    ): array {
        $family = (string)$plan['family'];
        $name = $this->planName($family, (string)($plan['tier'] ?? ''), (string)($plan['name'] ?? ''));
        $free = !empty($plan['is_free']);
        $monthly = (float)($plan['price_monthly'] ?? 0);
        $annual = (float)($plan['price_annual'] ?? 0);
        $monthlyText = $this->money($monthly, $currency);
        $annualMonthText = $this->money($annual / 12, $currency);
        $saving = (int)round($monthly * 12 - $annual);
        $trial = !$free && $trialDays > 0 && ($trialEligible[$family] ?? true);

        $quota = $plan['quotas'][0] ?? [];
        $requests = (int)($quota['requests_per_month'] ?? 0);
        $extra = $quota['extra_block'] ?? null;
        if ($family === 'qchat' && $requests === 0) {
            // The human-only tier: "0" would read as a broken plan, so it says so in words.
            $usage = [(string)__('Live chat'), (string)__('answered by your team')];
        } else {
            $usage = [
                number_format($requests),
                $family === 'qchat' ? (string)__('AI chat messages a month') : (string)__('searches a month'),
            ];
        }
        $extraFigure = is_array($extra)
            ? [
                (string)__(
                    '%1 per %2',
                    $this->money((float)$extra['price'], $currency),
                    number_format((int)$extra['requests'])
                ),
                (string)__('extra requests'),
            ]
            : [(string)__('None'), (string)__('extra requests')];

        return [
            'id' => (string)$plan['id'],
            'family' => $family,
            'name' => $name,
            'free' => $free,
            'popular' => !empty($plan['is_popular']),
            'disabled' => !$free && !$open,
            'monthly' => $monthlyText,
            'annual_month' => $annualMonthText,
            'monthly_note' => $free
                ? (string)__('Free forever - no card')
                : ($trial ? (string)__('%1-day free trial', $trialDays) : ($vat !== ''
                    ? (string)__('billed monthly, plus %1% VAT', $vat)
                    : (string)__('billed monthly'))),
            'annual_note' => $free
                ? (string)__('Free forever - no card')
                : (string)__('billed %1 yearly', $this->money($annual, $currency)),
            'saving' => $free || $saving <= 0 ? '' : $this->money((float)$saving, $currency),
            'figures' => [$usage, $extraFigure],
            'annual_total' => $free ? '—' : $this->money($annual, $currency),
            'trial_label' => $free
                ? (string)__('Free plan')
                : ($trial ? (string)__('%1 days', $trialDays) : '—'),
            'cta' => $free ? (string)__('Start the free plan') : (string)__('Continue with %1', $name),
            'note_monthly' => $free
                ? (string)__('%1 · free', $name)
                : ($vat !== ''
                    ? (string)__('%1 · %2/mo · billed monthly, plus %3% VAT', $name, $monthlyText, $vat)
                    : (string)__('%1 · %2/mo · billed monthly', $name, $monthlyText)),
            'note_annual' => $free
                ? (string)__('%1 · free', $name)
                : (string)__('%1 · %2/mo · billed yearly', $name, $annualMonthText),
            'sort' => $monthly,
        ];
    }

    /**
     * "QSearch Growth", from the plan's family and tier; a custom plan by the name Quissly gave it.
     *
     * @param string $family
     * @param string $tier
     * @param string $name A custom plan's own name, '' for none
     * @return string
     */
    public function planName(string $family, string $tier, string $name = ''): string
    {
        $families = ['qsearch' => 'QSearch', 'qchat' => 'QChat'];
        $tiers = [
            'free' => __('Free'),
            'basic' => __('Basic'),
            'starter' => __('Starter'),
            'growth' => __('Growth'),
            'scale' => __('Scale'),
        ];
        $label = $name !== '' ? $name : (string)($tiers[$tier] ?? ucfirst($tier));
        return trim(($families[$family] ?? ucfirst($family)) . ' ' . $label);
    }

    /**
     * A price as the merchant reads it: "$89", "$75.65".
     *
     * @param float $amount
     * @param string $currency
     * @return string
     */
    protected function money(float $amount, string $currency): string
    {
        $symbols = ['USD' => '$', 'EUR' => '€', 'GBP' => '£'];
        $whole = abs($amount - round($amount)) < 0.005;
        $number = number_format($amount, $whole ? 0 : 2);
        return isset($symbols[$currency]) ? $symbols[$currency] . $number : $currency . ' ' . $number;
    }
}

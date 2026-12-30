<?php
/**
 * Copyright © Quissly. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Quissly\Search\Model\Events;

use Laminas\Uri\UriFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Quissly\Search\Model\Api\ConsoleHttp;
use Quissly\Search\Model\Config\Settings;

/**
 * Tells Quissly that a store installed the module or removed it (POST /v2beta/integrations/lifecycle),
 * which posts it in its team's Slack: the store's address, name and contact email, and versions.
 * Who did it is not known: Magento installs and removes a module from the command line.
 *
 * Sent before any website is connected, so with Quissly's integrations token, which is not a
 * secret, and no store key. Run by the per-minute events cron, before the version report: a store
 * with no version report yet and no connected website is a new one; any other store was only
 * updated and sends nothing. When Quissly does not take it, it is tried again an hour later.
 *
 * A request to pay a plan by invoice (Setup's plan step) goes the same way, at once.
 *
 * A removal is told by Setup/Uninstall, once: only `bin/magento module:uninstall` runs it. Disabling
 * the module or deleting its files runs none of its code and stays unseen.
 */
class InstallNotice
{
    public const URL = Settings::DEFAULT_API_BASE_URL . '/v2beta/integrations/lifecycle';
    /** Not a secret: Quissly gives the same one to every plugin, for these reports only. */
    private const TOKEN = '3wej2Q6Rfb3c79GvneDPhj1FDhB9oz_dxgNWqpehCE4';
    /** {pending, tried_at, installed_at} */
    public const FLAG = 'quissly_install_notice';
    /** An invoice request Quissly has not taken yet: {admin_email, plan, price, tried_at} */
    public const FLAG_INVOICE = 'quissly_invoice_notice';
    public const RETRY = 3600;
    /** Quissly's limits, in characters. */
    private const FIELDS = [
        'shop' => 255,
        'store_name' => 255,
        'email' => 255,
        'version' => 50,
        'platform_version' => 100,
        'php_version' => 50,
        'country' => 100,
        'language' => 50,
    ];

    /**
     * @param FlagManager $flags
     * @param Settings $settings
     * @param StoreManagerInterface $storeManager
     * @param ScopeConfigInterface $config
     * @param ProductMetadataInterface $magento
     * @param VersionReport $versionReport
     * @param ConsoleHttp $http
     */
    public function __construct(
        private readonly FlagManager $flags,
        private readonly Settings $settings,
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $config,
        private readonly ProductMetadataInterface $magento,
        private readonly VersionReport $versionReport,
        private readonly ConsoleHttp $http
    ) {
    }

    /**
     * Send the notice when this store is new and Quissly has not taken it yet.
     *
     * @param int $now
     * @return void
     */
    public function run(int $now): void
    {
        $this->sendInvoice($now);
        $state = $this->flags->getFlagData(self::FLAG);
        if (!is_array($state)) {
            $new = $this->isNewStore();
            $state = ['pending' => $new, 'tried_at' => 0, 'installed_at' => $new ? $now : 0];
            $this->flags->saveFlag(self::FLAG, $state);
        }
        if (empty($state['pending']) || $now - (int)($state['tried_at'] ?? 0) < self::RETRY) {
            return;
        }
        $state['tried_at'] = $now;
        $this->flags->saveFlag(self::FLAG, $state);
        $status = $this->post(['event' => 'installed'] + $this->body());
        // 422: Quissly will never take it.
        if (($status >= 200 && $status < 300) || $status === 422) {
            $state['pending'] = false;
            $this->flags->saveFlag(self::FLAG, $state);
        }
    }

    /**
     * The merchant asks to pay a plan by invoice.
     *
     * Quissly's team sends it and switches the plan on by hand, so they are told now, and by the cron an
     * hour later when this did not reach them.
     *
     * @param string $plan
     * @param string $price in words, e.g. "$89 / month"
     * @param string $adminEmail
     * @param int $now
     * @return void
     */
    public function invoice(string $plan, string $price, string $adminEmail, int $now): void
    {
        $this->flags->saveFlag(
            self::FLAG_INVOICE,
            ['plan' => $plan, 'price' => $price, 'admin_email' => $adminEmail, 'tried_at' => 0]
        );
        $this->sendInvoice($now);
    }

    /**
     * Send an invoice request when one is due. Never throws.
     *
     * @param int $now
     * @return void
     */
    private function sendInvoice(int $now): void
    {
        try {
            $request = $this->flags->getFlagData(self::FLAG_INVOICE);
            if (!is_array($request) || $now - (int)($request['tried_at'] ?? 0) < self::RETRY) {
                return;
            }
            $request['tried_at'] = $now;
            $this->flags->saveFlag(self::FLAG_INVOICE, $request);
            $status = $this->post([
                'event' => 'invoice_requested',
                'plan' => mb_substr((string)($request['plan'] ?? ''), 0, 255),
                'price' => mb_substr((string)($request['price'] ?? ''), 0, 100),
                'admin_email' => mb_substr((string)($request['admin_email'] ?? ''), 0, 255),
            ] + $this->body());
            if (($status >= 200 && $status < 300) || $status === 422) {
                $this->flags->deleteFlag(self::FLAG_INVOICE);
            }
        } catch (\Throwable $e) {
            unset($e); // the merchant goes on; the cron tries again
        }
    }

    /**
     * Say that the module is being removed. Never throws.
     *
     * @param int $now
     * @return void
     */
    public function removed(int $now): void
    {
        try {
            $at = (int)(((array)$this->flags->getFlagData(self::FLAG))['installed_at'] ?? 0);
            $this->post([
                'event' => 'removed',
                'installed_days' => $at > 0 ? max(0, intdiv($now - $at, 86400)) : null,
            ] + $this->body());
        } catch (\Throwable $e) {
            unset($e); // the removal goes on
        }
    }

    /**
     * One call to Quissly, a few seconds at most.
     *
     * @param array $body
     * @return int the answer's HTTP status, 0 for none
     */
    private function post(array $body): int
    {
        $answer = $this->http->request(
            'POST',
            self::URL,
            ['X-Platform' => VersionReport::PLATFORM, 'X-Integrations-Token' => self::TOKEN],
            (string)json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            5
        );
        return (int)($answer['status'] ?? 0);
    }

    /**
     * Whether the module never ran here before.
     *
     * @return bool
     */
    private function isNewStore(): bool
    {
        if ($this->flags->getFlagData(VersionReport::FLAG)) {
            return false;
        }
        foreach ($this->storeManager->getWebsites() as $website) {
            if ($this->settings->isConfigured((int)$website->getId())) {
                return false;
            }
        }
        return true;
    }

    /**
     * What the store says about itself, within Quissly's limits.
     *
     * @return array<string, string>
     */
    private function body(): array
    {
        $store = $this->storeManager->getDefaultStoreView();
        $name = trim((string)$this->config->getValue('general/store_information/name'));
        $facts = [
            'shop' => $store === null ? '' : $this->host((string)$store->getBaseUrl(UrlInterface::URL_TYPE_WEB)),
            'store_name' => $name !== '' ? $name : ($store === null ? '' : (string)$store->getName()),
            'email' => (string)$this->config->getValue('trans_email/ident_general/email'),
            'version' => $this->versionReport->installedVersion(),
            'platform_version' => $this->magento->getEdition() . ' ' . $this->magento->getVersion(),
            'php_version' => PHP_VERSION,
            'country' => (string)$this->config->getValue('general/country/default'),
            'language' => (string)$this->config->getValue('general/locale/code'),
        ];
        $body = ['platform' => VersionReport::PLATFORM];
        foreach (self::FIELDS as $field => $limit) {
            $body[$field] = mb_substr($facts[$field], 0, $limit);
        }
        return $body;
    }

    /**
     * The host of a base URL, '' when it has none.
     *
     * @param string $baseUrl
     * @return string
     */
    private function host(string $baseUrl): string
    {
        try {
            return strtolower((string)UriFactory::factory($baseUrl)->getHost());
        } catch (\Throwable $e) {
            return '';
        }
    }
}

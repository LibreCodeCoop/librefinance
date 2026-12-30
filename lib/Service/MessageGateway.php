<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\AppInfo\Application;
use OCA\LibreFinance\Domain\Messages\MessageContact;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The optional Two-Factor Gateway app, through the service that it keeps stable for other apps.
 * LibreFinance has no credentials of any provider. Without the app, no channel is available.
 */
class MessageGateway {
    private const APP = 'twofactor_gateway';
    private const SERVICE = 'OCA\\TwoFactorGateway\\Service\\GatewayDirectIntegrationService';

    public function __construct(private IAppManager $apps, private ContainerInterface $container,
        private IAppConfig $config, private LoggerInterface $logger) {}

    /** @return array{installed:bool,ready:list<string>,channels:list<string>,templateName:string,templateLanguage:string} */
    public function settings(): array {
        return ['installed' => $this->service() !== null,
            'ready' => array_values(array_filter(MessageContact::CHANNELS, $this->isReady(...))),
            'channels' => $this->allowed(),
            'templateName' => $this->config->getAppValueString('message_template_name'),
            'templateLanguage' => $this->config->getAppValueString('message_template_language')];
    }

    /** @param array<mixed> $channels */
    public function save(array $channels, string $templateName, string $templateLanguage): void {
        if (array_diff($channels, MessageContact::CHANNELS) !== []) {
            throw new DomainException('invalid_message_channel');
        }
        if (preg_match('/^[a-z0-9_]{0,256}$/D', $templateName) !== 1 || preg_match('/^(?:[a-z]{2,3}(?:_[A-Z]{2})?)?$/D', $templateLanguage) !== 1
            || in_array('whatsappbusiness', $channels, true) && ($templateName === '' || $templateLanguage === '')) {
            throw new DomainException('invalid_message_template');
        }
        $this->config->setAppValueArray('message_channels', array_values(array_unique($channels)));
        $this->config->setAppValueString('message_template_name', $templateName);
        $this->config->setAppValueString('message_template_language', $templateLanguage);
    }

    /** @return list<string> Channels that the administrator allowed and that can send now */
    public function available(): array {
        return array_values(array_filter($this->allowed(), $this->isReady(...)));
    }

    /** A code that proves the address, with the template that the gateway already uses for codes. */
    public function sendCode(string $channel, string $address, string $text, string $code): void {
        $this->send($channel, $address, $text, ['code' => $code]);
    }

    /** A notice with a link. WhatsApp Business only accepts the template that the administrator chose. */
    public function sendNotice(string $channel, string $address, string $text, string $link): void {
        $this->send($channel, $address, $text . ' ' . $link, $channel !== 'whatsappbusiness' ? [] : [
            'template_name' => $this->config->getAppValueString('message_template_name'),
            'template_language' => $this->config->getAppValueString('message_template_language'),
            'template_category' => 'UTILITY', 'body_parameters' => [$link], 'expected_body_parameter_count' => 1]);
    }

    /** @param array<string,mixed> $extra */
    private function send(string $channel, string $address, string $text, array $extra): void {
        if (!in_array($channel, $this->available(), true)) {
            throw new DomainException('message_channel_unavailable');
        }
        try {
            $this->service()?->send($channel, $address, $text, $extra);
        } catch (\Throwable $e) {
            // The message of the error may have the address or the text: only its class is kept.
            $this->logger->warning('A message could not be sent', ['app' => Application::APP_ID, 'channel' => $channel, 'error' => $e::class]);
            throw new DomainException('message_not_sent');
        }
    }

    /** @return list<string> */
    private function allowed(): array {
        return array_values(array_intersect(MessageContact::CHANNELS, $this->config->getAppValueArray('message_channels')));
    }

    private function isReady(string $channel): bool {
        try {
            return $this->service()?->isGatewayComplete($channel) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The service of the other app, or null when it is missing, disabled or too old. */
    protected function service(): ?object {
        if (!$this->apps->isEnabledForAnyone(self::APP)) {
            return null;
        }
        try {
            $this->apps->loadApp(self::APP);
            $service = $this->container->get(self::SERVICE);
        } catch (\Throwable) {
            return null;
        }
        return is_object($service) && is_callable([$service, 'send']) && is_callable([$service, 'isGatewayComplete']) ? $service : null;
    }
}

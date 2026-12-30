<?php

declare(strict_types=1);

namespace OCA\BetterComments\Settings;

use OCA\BetterComments\AppInfo\Application;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Settings\DeclarativeSettingsTypes;
use OCP\Settings\IDeclarativeSettingsFormWithHandlers;

class WebhookSettings implements IDeclarativeSettingsFormWithHandlers {
	private IL10N $l;

	public function __construct(
		IFactory $l10nFactory,
		private IAppConfig $appConfig,
	) {
		$this->l = $l10nFactory->get(Application::APP_ID);
	}

	public function getSchema(): array {
		return [
			// Without the app id: the settings page strips it and could not save
			'id' => 'webhooks',
			'priority' => 50,
			'section_type' => DeclarativeSettingsTypes::SECTION_TYPE_ADMIN,
			'section_id' => 'additional',
			'storage_type' => DeclarativeSettingsTypes::STORAGE_TYPE_EXTERNAL,
			'title' => 'Better Comments',
			'description' => $this->l->t('Every new comment and every decision on an image, video or audio file is sent to these addresses as an HTTP POST with JSON.'),
			'fields' => [
				[
					'id' => 'webhook_urls',
					'title' => $this->l->t('Webhook URLs'),
					'description' => $this->l->t('Separate several addresses with spaces.'),
					'type' => DeclarativeSettingsTypes::TEXT,
					'placeholder' => 'https://example.com/webhook',
					'default' => '',
				],
			],
		];
	}

	public function getValue(string $fieldId, IUser $user): string {
		return $this->appConfig->getAppValueString('webhook_urls');
	}

	public function setValue(string $fieldId, mixed $value, IUser $user): void {
		// Webhook URLs often contain a secret
		$this->appConfig->setAppValueString('webhook_urls', (string)$value, sensitive: true);
	}
}

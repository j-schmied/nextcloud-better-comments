<?php

declare(strict_types=1);

namespace OCA\BetterComments\Settings;

use OCA\BetterComments\AppInfo\Application;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OCP\Settings\DeclarativeSettingsTypes;
use OCP\Settings\IDeclarativeSettingsForm;

class WebhookSettings implements IDeclarativeSettingsForm {
	private IL10N $l;

	public function __construct(IFactory $l10nFactory) {
		$this->l = $l10nFactory->get(Application::APP_ID);
	}

	public function getSchema(): array {
		return [
			'id' => 'better_comments_webhooks',
			'priority' => 50,
			'section_type' => DeclarativeSettingsTypes::SECTION_TYPE_ADMIN,
			'section_id' => 'additional',
			'storage_type' => DeclarativeSettingsTypes::STORAGE_TYPE_INTERNAL,
			'title' => 'Better Comments',
			'description' => $this->l->t('Every new comment on an image, video or audio file is sent to these addresses as an HTTP POST with JSON.'),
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
}

<?php

declare(strict_types=1);

namespace fostercommerce\shipments\web\assets\emaileditor;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;
use fostercommerce\shipments\Plugin;

/**
 * The email editor: variable pills in the subject, recipients and body, and the Preview tab. Built from `src` with `npm run build`.
 */
class EmailEditorAsset extends AssetBundle
{
	public function init(): void
	{
		$this->sourcePath = __DIR__ . '/dist';

		$this->depends = [
			CpAsset::class,
		];

		$this->css[] = 'email-editor.css';
		$this->js[] = 'email-editor.js';

		parent::init();
	}

	public function registerAssetFiles($view): void
	{
		parent::registerAssetFiles($view);

		if ($view instanceof View) {
			$view->registerTranslations(Plugin::HANDLE, [
				'emails.insertVariable',
				'emails.removeVariable',
				'emails.linkPrompt',
				'emails.requestFailed',
			]);
		}
	}
}

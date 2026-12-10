<?php

declare(strict_types=1);

namespace fostercommerce\shipments\web\assets\emaileditor;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * The email editor's styles alone, for the email list's variable pills.
 */
class EmailStylesAsset extends AssetBundle
{
	public function init(): void
	{
		$this->sourcePath = __DIR__ . '/dist';

		$this->depends = [
			CpAsset::class,
		];

		$this->css[] = 'email-editor.css';

		parent::init();
	}
}

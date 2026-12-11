<?php

declare(strict_types=1);

namespace fostercommerce\shipments\models;

use Craft;
use craft\base\Model;
use craft\commerce\elements\conditions\orders\OrderCondition;
use craft\commerce\elements\Order;
use craft\commerce\helpers\Locale as LocaleHelper;
use craft\elements\conditions\ElementConditionInterface;
use craft\helpers\App;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\View;
use fostercommerce\shipments\Plugin;
use fostercommerce\shipments\records\Email as EmailRecord;
use yii\base\InvalidArgumentException;

/**
 * @property-read string $cpEditUrl
 * @property ?string $to
 * @property ?string $bcc
 * @property ?string $cc
 * @property ElementConditionInterface|string|array<array-key, mixed>|null $orderCondition
 */
class Email extends Model
{
	public ?int $id = null;

	public ?string $name = null;

	public ?string $subject = null;

	/**
	 * @var string|null HTML with `{order:reference}`-style tokens
	 */
	public ?string $body = null;

	public string $recipientType = EmailRecord::TYPE_CUSTOMER;

	public ?string $replyTo = null;

	public bool $enabled = true;

	public ?string $templatePath = null;

	public ?string $plainTextTemplatePath = null;

	public string $language = EmailRecord::LOCALE_ORDER_LANGUAGE;

	public ?string $uid = null;

	private ?string $_to = null;

	private ?string $_bcc = null;

	private ?string $_cc = null;

	private ?ElementConditionInterface $_orderCondition = null;

	public function getOrderCondition(): ElementConditionInterface
	{
		$condition = $this->_orderCondition ?? new OrderCondition();
		$condition->mainTag = 'div';
		$condition->name = 'orderCondition';

		return $condition;
	}

	/**
	 * @param ElementConditionInterface|string|array<array-key, mixed>|null $condition
	 */
	public function setOrderCondition(ElementConditionInterface|string|array|null $condition): void
	{
		if ($condition === null || $condition === '' || $condition === []) {
			$this->_orderCondition = null;
			return;
		}

		if (is_string($condition)) {
			$condition = Json::decodeIfJson($condition);
		}

		if (! $condition instanceof ElementConditionInterface) {
			/** @var array{class: class-string<OrderCondition>} $condition */
			$condition['class'] = OrderCondition::class;
			$condition = Craft::$app->getConditions()->createCondition($condition);
		}

		$condition->forProjectConfig = false;
		$this->_orderCondition = $condition;
	}

	public function setTo(?string $to): void
	{
		$this->_to = $to;
	}

	public function getTo(bool $parse = true): ?string
	{
		if (! $parse) {
			return $this->_to;
		}

		$parsed = App::parseEnv($this->_to);
		return is_string($parsed) ? $parsed : null;
	}

	public function setBcc(?string $bcc): void
	{
		$this->_bcc = $bcc;
	}

	public function getBcc(bool $parse = true): ?string
	{
		if (! $parse) {
			return $this->_bcc;
		}

		$parsed = App::parseEnv($this->_bcc);
		return is_string($parsed) ? $parsed : null;
	}

	public function setCc(?string $cc): void
	{
		$this->_cc = $cc;
	}

	public function getCc(bool $parse = true): ?string
	{
		if (! $parse) {
			return $this->_cc;
		}

		$parsed = App::parseEnv($this->_cc);
		return is_string($parsed) ? $parsed : null;
	}

	/**
	 * Returns the language the email template should render in.
	 */
	public function getRenderLanguage(?Order $order = null): string
	{
		$language = $this->language;

		if (! $order instanceof Order && $language === EmailRecord::LOCALE_ORDER_LANGUAGE) {
			throw new InvalidArgumentException('Cannot resolve email language without an order when language is set to "orderLanguage".');
		}

		if ($order instanceof Order && $language === EmailRecord::LOCALE_ORDER_LANGUAGE) {
			return $order->orderLanguage ?? Craft::$app->getSites()->getPrimarySite()->language;
		}

		return $language;
	}

	public function getCpEditUrl(): string
	{
		return UrlHelper::cpUrl('shipments/settings/emails/' . ($this->id ?? ''));
	}

	/**
	 * @return array<string, string|array{optgroup: string}> labels keyed by language, as Commerce's email settings list them
	 */
	public static function languageOptions(): array
	{
		return [
			EmailRecord::LOCALE_ORDER_LANGUAGE => Craft::t(Plugin::HANDLE, 'emails.language.orderLanguage'),
			...LocaleHelper::getSiteAndOtherLanguages(),
		];
	}

	/**
	 * Checks addresses that are already final, since one with Twig, a variable or an environment variable only resolves as it sends.
	 */
	public function validateAddresses(string $attribute): void
	{
		// To is unused unless the recipient type is Custom, and the editor hides it
		if ($attribute === 'to' && $this->recipientType !== EmailRecord::TYPE_CUSTOM) {
			return;
		}

		$value = trim((string) match ($attribute) {
			'to' => $this->getTo(false),
			'cc' => $this->getCc(false),
			'bcc' => $this->getBcc(false),
			default => $this->replyTo,
		});
		if ($value === '' || preg_match('/[{$]|^@/', $value) === 1) {
			return;
		}

		$addresses = (array) preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
		$invalidAddresses = array_filter($addresses, static fn (mixed $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) === false);
		if ($invalidAddresses !== []) {
			$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.invalidAddresses'));
		}
	}

	public function validateTemplatePath(string $attribute): void
	{
		$templatePath = (string) $this->{$attribute};
		if ($templatePath !== '' && ! Craft::$app->getView()->doesTemplateExist($templatePath, View::TEMPLATE_MODE_SITE)) {
			$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.templateNotFound'));
		}
	}

	/**
	 * @return array<array-key, mixed>
	 */
	protected function defineRules(): array
	{
		return [
			[['name', 'subject', 'language'], 'required'],
			[['body'],
				'required',
				'when' => static fn (self $email): bool => $email->templatePath === null || $email->templatePath === '',
				'message' => Craft::t(Plugin::HANDLE, 'error.bodyOrTemplateRequired')],
			[['language'],
				'in',
				'range' => array_keys(self::languageOptions())],
			[['to', 'cc', 'bcc', 'replyTo'], 'validateAddresses'],
			[['templatePath', 'plainTextTemplatePath'], 'validateTemplatePath'],
			[['recipientType'],
				'in',
				'range' => [EmailRecord::TYPE_CUSTOMER, EmailRecord::TYPE_CUSTOM]],
			[['to'],
				'required',
				'when' => static fn (self $email): bool => $email->recipientType === EmailRecord::TYPE_CUSTOM,
				'message' => Craft::t(Plugin::HANDLE, 'error.toRequiredForCustom')],
			[[
				'bcc',
				'body',
				'cc',
				'enabled',
				'id',
				'language',
				'name',
				'plainTextTemplatePath',
				'recipientType',
				'replyTo',
				'subject',
				'templatePath',
				'to',
				'uid',
			], 'safe'],
		];
	}
}

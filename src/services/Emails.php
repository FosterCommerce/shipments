<?php

declare(strict_types=1);

namespace fostercommerce\shipments\services;

use Craft;
use craft\base\FieldInterface;
use craft\commerce\elements\Order;
use craft\commerce\helpers\Locale;
use craft\commerce\models\LineItem;
use craft\db\Query;
use craft\elements\Address;
use craft\enums\CmsEdition;
use craft\helpers\App;
use craft\helpers\Html;
use craft\helpers\HtmlPurifier;
use craft\helpers\Json;
use craft\helpers\Template;
use craft\helpers\Typecast;
use craft\mail\Message;
use craft\web\View;
use DateTime;
use Exception as PhpException;
use fostercommerce\shipments\db\Table;
use fostercommerce\shipments\events\DefineCustomerRecipientsEvent;
use fostercommerce\shipments\events\ShipmentEmailEvent;
use fostercommerce\shipments\models\Email;
use fostercommerce\shipments\models\ShipmentEmailContext;
use fostercommerce\shipments\Plugin;
use fostercommerce\shipments\records\Email as EmailRecord;
use Illuminate\Support\Collection;
use Stringable;
use Throwable;
use yii\base\Component;
use yii\base\Exception;

/**
 * Shipment email CRUD + send. Stored in the database only, so each environment edits its own emails.
 */
class Emails extends Component
{
	/**
	 * @event ShipmentEmailEvent Fired before a shipment email sends, after it's rendered. Not fired for a preview or test send.
	 *
	 * ```php
	 * Event::on(Emails::class, Emails::EVENT_BEFORE_SEND_EMAIL, function (ShipmentEmailEvent $event) {
	 *     $event->message->setBcc([...array_keys($event->message->getBcc() ?: []), 'fulfillment@your-store.example']);
	 * });
	 * ```
	 */
	public const EVENT_BEFORE_SEND_EMAIL = 'beforeSendEmail';

	/**
	 * @event DefineCustomerRecipientsEvent Fired each time an email renders: a send, a preview or a test send. A Customer email
	 * goes to these recipients, and every email prints them in `{order:email}`.
	 *
	 * ```php
	 * Event::on(Emails::class, Emails::EVENT_DEFINE_CUSTOMER_RECIPIENTS, function (DefineCustomerRecipientsEvent $event) {
	 *     $event->recipients['purchasing@your-store.example'] = 'Purchasing';
	 * });
	 * ```
	 */
	public const EVENT_DEFINE_CUSTOMER_RECIPIENTS = 'defineCustomerRecipients';

	/**
	 * Tokens an email can use, by group, with the translation key of each label. The order's own fields add more.
	 */
	public const TOKENS = [
		'tokens.group.order' => [
			'order:reference' => 'tokens.orderReference',
			'order:number' => 'tokens.orderNumber',
			'order:date' => 'tokens.orderDate',
			'order:total' => 'tokens.orderTotal',
			'order:customerName' => 'tokens.orderCustomerName',
			'order:email' => 'tokens.orderEmail',
			'order:shippingMethod' => 'tokens.orderShippingMethod',
			'order:shippingAddress' => 'tokens.orderShippingAddress',
			'order:billingAddress' => 'tokens.orderBillingAddress',
		],
		'tokens.group.shipment' => [
			'shipment:reference' => 'tokens.shipmentReference',
			'shipment:status' => 'tokens.shipmentStatus',
			'shipment:shippedDate' => 'tokens.shipmentShippedDate',
			'shipment:carrier' => 'tokens.shipmentCarrier',
			'shipment:service' => 'tokens.shipmentService',
			'shipment:trackingNumber' => 'tokens.shipmentTrackingNumber',
			'shipment:trackingUrl' => 'tokens.shipmentTrackingUrl',
			'shipment:trackingLink' => 'tokens.shipmentTrackingLink',
			'shipment:tracking' => 'tokens.shipmentTracking',
			'shipment:lineItems' => 'tokens.shipmentLineItems',
		],
		'tokens.group.site' => [
			'site:name' => 'tokens.siteName',
			'site:url' => 'tokens.siteUrl',
		],
	];

	// Marks a blank token, so only the line it empties is removed
	private const BLANK_TOKEN = "\u{2063}";

	/**
	 * @var Collection<int, Email>|null
	 */
	private ?Collection $allEmails = null;

	/**
	 * @return Collection<int, Email>
	 */
	public function getAllEmails(): Collection
	{
		if (! $this->allEmails instanceof Collection) {
			$this->allEmails = collect();

			/** @var list<array<string, mixed>> $rows */
			$rows = (new Query())
				->select([
					'id',
					'name',
					'subject',
					'body',
					'recipientType',
					'to',
					'bcc',
					'cc',
					'replyTo',
					'enabled',
					'templatePath',
					'plainTextTemplatePath',
					'language',
					'orderCondition',
					'uid',
				])
				->from(Table::EMAILS)
				->orderBy([
					'name' => SORT_ASC,
				])
				->all();

			foreach ($rows as $row) {
				$this->allEmails->push($this->modelFromRow($row));
			}
		}

		return $this->allEmails;
	}

	/**
	 * Finds an email by id.
	 */
	public function getEmailById(int $id): ?Email
	{
		return $this->getAllEmails()->firstWhere('id', $id);
	}

	/**
	 * Finds an email by uid.
	 */
	public function getEmailByUid(string $uid): ?Email
	{
		return $this->getAllEmails()->firstWhere('uid', $uid);
	}

	/**
	 * @throws Exception
	 */
	public function saveEmail(Email $email, bool $runValidation = true): bool
	{
		$isNewEmail = $email->id === null;

		if ($runValidation && ! $email->validate()) {
			Craft::warning(
				'Email not saved due to validation errors: ' . Json::encode($email->getErrors()),
				Plugin::HANDLE,
			);
			return false;
		}

		$emailRecord = $isNewEmail ? new EmailRecord() : EmailRecord::findOne($email->id);

		if (! $emailRecord instanceof EmailRecord) {
			throw new Exception("No email exists with id {$email->id}.");
		}

		$emailRecord->name = (string) $email->name;
		$emailRecord->subject = (string) $email->subject;
		$emailRecord->body = $this->emptyToNull($email->body);
		$emailRecord->recipientType = $email->recipientType;
		$emailRecord->to = $this->emptyToNull($email->getTo(false));
		$emailRecord->bcc = $this->emptyToNull($email->getBcc(false));
		$emailRecord->cc = $this->emptyToNull($email->getCc(false));
		$emailRecord->replyTo = $this->emptyToNull($email->replyTo);
		$emailRecord->enabled = $email->enabled;
		$emailRecord->templatePath = $this->emptyToNull($email->templatePath);
		$emailRecord->plainTextTemplatePath = $this->emptyToNull($email->plainTextTemplatePath);
		$emailRecord->language = $email->language;
		$emailRecord->orderCondition = Json::encode($email->getOrderCondition()->getConfig());
		$emailRecord->save(false);

		$email->id = $emailRecord->id;
		$email->uid = $emailRecord->uid;
		$this->allEmails = null;

		return true;
	}

	public function deleteEmailById(int $id): bool
	{
		$emailRecord = EmailRecord::findOne($id);
		if (! $emailRecord instanceof EmailRecord) {
			return false;
		}

		Plugin::getInstance()->transitionEmails->pruneForEmailId($id);
		$emailRecord->delete();
		$this->allEmails = null;

		return true;
	}

	/**
	 * Renders + sends one shipment notification email.
	 *
	 * @throws Throwable
	 */
	public function sendForShipment(Email $email, ShipmentEmailContext $context, string &$error = ''): bool
	{
		if (! $email->enabled) {
			$error = Craft::t(Plugin::HANDLE, 'error.emailNotEnabled');
			return false;
		}

		$message = $this->compose($email, $context, $error);
		if (! $message instanceof Message) {
			return false;
		}

		$event = new ShipmentEmailEvent([
			'email' => $email,
			'shipment' => $context->shipment,
			'order' => $context->order,
			'message' => $message,
		]);
		$this->trigger(self::EVENT_BEFORE_SEND_EMAIL, $event);

		if (! $event->isValid) {
			Craft::info("Email “{$email->name}” for shipment {$context->shipment->reference} was canceled by a plugin.", Plugin::HANDLE);
			return true;
		}

		if (! Craft::$app->getMailer()->send($message)) {
			$error = Craft::t(Plugin::HANDLE, 'error.shipmentEmailNotSent', [
				'email' => $email->name ?? '',
				'reference' => $context->shipment->reference,
			]);
			Craft::error($error, Plugin::HANDLE);
			return false;
		}

		return true;
	}

	/**
	 * @return array<string, array<string, string>> token labels by group label, with the order's own fields
	 */
	public function getTokenGroups(): array
	{
		$groups = [];
		foreach (self::TOKENS as $groupKey => $tokens) {
			$groups[Craft::t(Plugin::HANDLE, $groupKey)] = array_map(static fn (string $labelKey): string => Craft::t(Plugin::HANDLE, $labelKey), $tokens);
		}

		$orderFields = [];
		foreach ($this->orderFields() as $field) {
			$orderFields['order:field:' . $field->handle] = Craft::t('site', (string) $field->name);
		}

		if ($orderFields !== []) {
			$groups[Craft::t(Plugin::HANDLE, 'tokens.group.orderFields')] = $orderFields;
		}

		return $groups;
	}

	/**
	 * Renders a shipment email without sending it.
	 *
	 * @throws Throwable
	 */
	public function compose(Email $email, ShipmentEmailContext $context, string &$error = ''): ?Message
	{
		$view = Craft::$app->getView();
		$originalTemplateMode = $view->getTemplateMode();
		$originalLanguage = Craft::$app->language;
		$originalFormattingLocale = Craft::$app->getFormattingLocale();

		try {
			$view->setTemplateMode($view::TEMPLATE_MODE_SITE);
			Locale::switchAppLanguage($email->getRenderLanguage($context->order));
			return $this->composeMessage($email, $context, $error);
		} finally {
			$view->setTemplateMode($originalTemplateMode);
			Locale::switchAppLanguage($originalLanguage, $originalFormattingLocale->id);
		}
	}

	/**
	 * @return list<FieldInterface>
	 */
	private function orderFields(): array
	{
		$fieldLayout = Craft::$app->getFields()->getLayoutByType(Order::class);

		return $fieldLayout === null ? [] : array_values($fieldLayout->getCustomFields());
	}

	private function composeMessage(Email $email, ShipmentEmailContext $context, string &$error): ?Message
	{
		$view = Craft::$app->getView();
		$order = $context->order;

		$renderVariables = [
			'shipment' => $context->shipment,
			'order' => $order,
			'fromCode' => $context->fromCode,
			'toCode' => $context->toCode,
			'statusHistory' => $context->shipmentStatusHistory,
			'user' => $context->user,
			'message' => $context->message,
			'delivery' => $context->delivery,
			'booking' => $context->delivery,
			'references' => $context->delivery?->references ?? [],
		];

		$customerRecipients = $this->customerRecipients($email, $context);

		// Fill tokens after Twig, so a customer's own text in a token value never renders as Twig
		$textTokens = $this->tokenValues($context, $customerRecipients, html: false);
		$renderString = fn (string $template): string => $this->fillTokens($view->renderSandboxedString($template, $renderVariables), $textTokens);

		/** @var Message $newEmail */
		$newEmail = Craft::$app->getMailer()->compose();

		try {
			$isCustomerEmail = $email->recipientType === EmailRecord::TYPE_CUSTOMER;
			$recipients = $isCustomerEmail ? $customerRecipients : $this->renderAddresses($email->getTo(), $renderString);
			if ($recipients === []) {
				$error = $isCustomerEmail
					? Craft::t(Plugin::HANDLE, 'error.noCustomerEmail', [
						'order' => $order->getShortNumber(),
					])
					: Craft::t(Plugin::HANDLE, 'error.emailNoRecipient', [
						'email' => $email->name ?? '',
					]);
				Craft::error($error, Plugin::HANDLE);
				return null;
			}

			$newEmail->setTo($recipients);

			$bcc = $this->renderAddresses($email->getBcc(), $renderString);
			if ($bcc !== []) {
				$newEmail->setBcc($bcc);
			}

			$cc = $this->renderAddresses($email->getCc(), $renderString);
			if ($cc !== []) {
				$newEmail->setCc($cc);
			}

			$replyTo = $this->renderAddresses((string) App::parseEnv((string) $email->replyTo), $renderString);
			if ($replyTo !== []) {
				$newEmail->setReplyTo($replyTo);
			}

			$subject = $renderString((string) $email->subject);
			$newEmail->setSubject($subject);
		} catch (PhpException $phpException) {
			$this->recordRenderError($email, 'Subject or recipients', $phpException, $error);
			return null;
		}

		$templatePath = (string) $email->templatePath;
		// A template path renders the whole email, so a body saved before it was set stays unused
		// Purified after filling, since a customer's own text in a token can become a link's target
		$htmlTokens = array_map(static fn (string $tokenValue): string => $tokenValue === '' ? self::BLANK_TOKEN : $tokenValue, $this->tokenValues($context, $customerRecipients, html: true));
		$bodyHtml = $templatePath !== '' || $email->body === null ? '' : $this->withoutBlankTokenLines(HtmlPurifier::process($this->fillTokens($email->body, $htmlTokens, self::BLANK_TOKEN)));

		if ($templatePath !== '' && ! $view->doesTemplateExist($templatePath)) {
			$error = Craft::t(Plugin::HANDLE, 'error.emailTemplateMissing', [
				'templatePath' => $templatePath,
				'email' => $email->name ?? '',
			]);
			Craft::error($error, Plugin::HANDLE);
			return null;
		}

		$layoutVariables = [
			...$renderVariables,
			'emailKey' => 'shipments_email',
			'subject' => $subject,
			'body' => Template::raw($bodyHtml),
		];

		// Without a template path, the body renders in Craft's HTML email template, as Craft's own messages do on Pro
		$systemTemplate = Craft::$app->edition->value >= CmsEdition::Pro->value ? (string) Craft::$app->getMailer()->template : '';

		try {
			$newEmail->setHtmlBody(match (true) {
				$templatePath !== '' => $view->renderTemplate($templatePath, $layoutVariables),
				$systemTemplate !== '' => $view->renderTemplate($systemTemplate, $layoutVariables),
				default => $view->renderTemplate('_special/email.twig', $layoutVariables, View::TEMPLATE_MODE_CP),
			});

			if ($email->plainTextTemplatePath !== null && $email->plainTextTemplatePath !== '' && $view->doesTemplateExist($email->plainTextTemplatePath)) {
				$newEmail->setTextBody($view->renderTemplate($email->plainTextTemplatePath, $layoutVariables));
			} elseif ($bodyHtml !== '') {
				$newEmail->setTextBody($this->htmlToText($bodyHtml));
			}
		} catch (PhpException $phpException) {
			$this->recordRenderError($email, 'body', $phpException, $error);
			return null;
		}

		return $newEmail;
	}

	/**
	 * @param callable(string): string $renderString
	 * @return list<string>
	 */
	private function renderAddresses(?string $template, callable $renderString): array
	{
		if ($template === null || $template === '') {
			return [];
		}

		return array_values(array_filter((array) preg_split('/[\s,;]+/', $renderString($template))));
	}

	/**
	 * @return array<string, string> names keyed by email address
	 */
	private function customerRecipients(Email $email, ShipmentEmailContext $context): array
	{
		$customerEmail = (string) $context->order->getEmail();

		$event = new DefineCustomerRecipientsEvent([
			'email' => $email,
			'shipment' => $context->shipment,
			'order' => $context->order,
			'recipients' => $customerEmail === '' ? [] : [
				$customerEmail => '',
			],
		]);
		$this->trigger(self::EVENT_DEFINE_CUSTOMER_RECIPIENTS, $event);

		return $event->recipients;
	}

	/**
	 * @param array<string, string> $customerRecipients
	 * @return array<string, string> token values keyed by `{token}`, escaped for HTML when `$html` is true
	 */
	private function tokenValues(ShipmentEmailContext $context, array $customerRecipients, bool $html): array
	{
		$order = $context->order;
		$shipment = $context->shipment;
		$shippingAddress = $order->getShippingAddress();
		$escape = static fn (?string $value): string => $html ? Html::encode((string) $value) : (string) $value;

		$addressHtml = $shippingAddress instanceof Address ? Craft::$app->getAddresses()->formatAddress($shippingAddress) : '';
		$trackingUrl = (string) $shipment->trackingUrl;

		$orderLineItems = [];
		foreach ($order->getLineItems() as $orderLineItem) {
			$orderLineItems[$orderLineItem->id] = $orderLineItem;
		}

		$lineItemLines = [];
		foreach ($shipment->getLineItems() as $shipmentLineItem) {
			$orderLineItem = $orderLineItems[$shipmentLineItem->lineItemId] ?? null;
			$savedDescription = $shipmentLineItem->lineItemData['description'] ?? '';
			$description = $orderLineItem?->getDescription() ?? (is_string($savedDescription) ? $savedDescription : '');
			$lineItemLine = $escape("{$shipmentLineItem->qty} × {$description}");
			$optionsText = $orderLineItem instanceof LineItem ? $this->lineItemOptionsText($orderLineItem) : '';
			if ($optionsText !== '') {
				$lineItemLine .= $html ? '<br><small>' . Html::encode($optionsText) . '</small>' : "\n  {$optionsText}";
			}

			$lineItemLines[] = $lineItemLine;
		}

		$trackingNumber = (string) $shipment->trackingNumber;
		$trackingNumberHtml = $html && $trackingUrl !== '' ? Html::a(Html::encode($trackingNumber), $trackingUrl) : $escape($trackingNumber);

		$billingAddress = $order->getBillingAddress();
		$billingAddressHtml = $billingAddress instanceof Address ? Craft::$app->getAddresses()->formatAddress($billingAddress) : '';
		$formatter = Craft::$app->getFormatter();
		$site = $order->getOrderSite() ?? Craft::$app->getSites()->getPrimarySite();

		$values = [
			'{order:reference}' => $escape($order->reference ?? $order->getShortNumber()),
			'{order:number}' => $escape($order->number),
			'{order:date}' => $escape($order->dateOrdered instanceof DateTime ? $formatter->asDate($order->dateOrdered) : ''),
			'{order:total}' => $escape($order->totalPriceAsCurrency),
			'{order:customerName}' => $escape($shippingAddress?->fullName ?? $billingAddress?->fullName),
			'{order:email}' => $escape(implode(', ', array_keys($customerRecipients))),
			'{order:shippingMethod}' => $escape($order->shippingMethodName),
			'{order:shippingAddress}' => $html ? $addressHtml : $this->htmlToText($addressHtml),
			'{order:billingAddress}' => $html ? $billingAddressHtml : $this->htmlToText($billingAddressHtml),
			'{shipment:reference}' => $escape($shipment->reference),
			'{shipment:status}' => $escape($shipment->getStatusEnum()->label()),
			'{shipment:shippedDate}' => $escape($shipment->getDateShipped() instanceof DateTime ? $formatter->asDate($shipment->getDateShipped()) : ''),
			'{shipment:carrier}' => $escape($shipment->carrier),
			'{shipment:service}' => $escape($shipment->service),
			'{shipment:trackingNumber}' => $escape($shipment->trackingNumber),
			// A bare URL, for a link the editor wrote
			'{shipment:trackingUrl}' => $escape($trackingUrl),
			'{shipment:trackingLink}' => $html && $trackingUrl !== '' ? Html::a(Html::encode($trackingUrl), $trackingUrl) : $escape($trackingUrl),
			// Blank without a tracking number, so one body serves every shipment
			'{shipment:tracking}' => $trackingNumber === '' ? '' : Craft::t(Plugin::HANDLE, 'emails.trackingNumberLine', [
				'number' => $trackingNumberHtml,
			]),
			'{shipment:lineItems}' => implode($html ? '<br>' : "\n", $lineItemLines),
			'{site:name}' => $escape($site->getName()),
			'{site:url}' => $escape($site->getBaseUrl()),
		];

		foreach ($this->orderFields() as $field) {
			$values['{order:field:' . $field->handle . '}'] = $escape($this->fieldText($order->getFieldValue((string) $field->handle)));
		}

		return $values;
	}

	/**
	 * Removes the lines, paragraphs, headings and list items left empty by blank tokens, and keeps blank lines the author typed.
	 */
	private function withoutBlankTokenLines(string $html): string
	{
		$blank = self::BLANK_TOKEN;
		$lineBreak = '<br\s*/?>';
		$inlineTag = '</?(?:strong|em|s|a)\b[^>]*>';
		// Possessive, since a backtracking failure would return null and send an empty body
		$blanks = "(?:{$inlineTag}|\s)*+{$blank}(?:{$inlineTag}|\s|{$blank})*+";
		$block = '(p|li|h[1-6])';

		// Keep the inline tags on a removed line, since a tag's partner can be on another line
		$inlineTagsIn = static fn (string $removed): string => preg_match_all("#{$inlineTag}#", $removed, $tagMatches) > 0 ? implode('', $tagMatches[0]) : '';

		$html = (string) preg_replace(
			[
				"#<{$block}>(?:\s|{$lineBreak})*+{$blanks}(?:\s|{$lineBreak}|{$inlineTag}|{$blank})*+</\\1>#u",
			],
			'',
			$html,
		);
		$html = (string) preg_replace_callback_array([
			"#{$lineBreak}({$blanks})(?={$lineBreak})#u" => static fn (array $lineMatches): string => $inlineTagsIn($lineMatches[1]),
			"#<{$block}>({$blanks}){$lineBreak}#u" => static fn (array $lineMatches): string => "<{$lineMatches[1]}>" . $inlineTagsIn($lineMatches[2]),
			"#{$lineBreak}({$blanks})</{$block}>#u" => static fn (array $lineMatches): string => $inlineTagsIn($lineMatches[1]) . "</{$lineMatches[2]}>",
		], $html);

		// Remove inline pairs and list items left empty, innermost first; our editor wraps item text in a paragraph
		do {
			$html = (string) preg_replace(['#<(strong|em|s|a)\b[^>]*></\1>#', '#<(li|ul)>\s*</\1>#'], '', $html, -1, $emptiedCount);
		} while ($emptiedCount > 0);

		// Strip the percent-encoded marker too, since purifying encodes it in an href
		return str_replace([$blank, rawurlencode($blank)], '', $html);
	}

	/**
	 * Skips option names starting with "_", which mark internal options.
	 */
	private function lineItemOptionsText(LineItem $lineItem): string
	{
		$optionParts = [];
		foreach ($lineItem->getOptions() as $optionName => $optionValue) {
			if (str_starts_with((string) $optionName, '_')) {
				continue;
			}

			$optionText = is_string($optionValue) ? $optionValue : Json::encode($optionValue);
			$optionParts[] = "{$optionName}: {$optionText}";
		}

		return implode(' · ', $optionParts);
	}

	/**
	 * Text for a field's value, or an empty string for a value with no text form, such as a relation.
	 */
	private function fieldText(mixed $value): string
	{
		return match (true) {
			is_string($value), is_int($value), is_float($value) => (string) $value,
			is_bool($value) => Craft::t('app', $value ? 'Yes' : 'No'),
			$value instanceof DateTime => Craft::$app->getFormatter()->asDate($value),
			$value instanceof Stringable => (string) $value,
			default => '',
		};
	}

	/**
	 * @param array<string, string> $tokenValues
	 */
	private function fillTokens(string $text, array $tokenValues, string $deletedFieldValue = ''): string
	{
		// Blank for a deleted order field, and left as typed for a mistyped token so the preview shows it
		return (string) preg_replace_callback(
			'/\{[a-zA-Z]+:[a-zA-Z0-9:_-]+\}/',
			static fn (array $tokenMatches): string => $tokenValues[$tokenMatches[0]] ?? (str_starts_with($tokenMatches[0], '{order:field:') ? $deletedFieldValue : $tokenMatches[0]),
			$text,
		);
	}

	private function htmlToText(string $html): string
	{
		// Keep each link's URL and each list item's bullet, since the tags are stripped
		$withLinks = (string) preg_replace_callback(
			'#<a\s[^>]*href="([^"]*)"[^>]*>(.*?)</a>#is',
			static fn (array $linkMatches): string => in_array($linkMatches[1], ['', strip_tags($linkMatches[2])], true) ? $linkMatches[2] : "{$linkMatches[2]} ({$linkMatches[1]})",
			$html,
		);
		$withBullets = (string) preg_replace('#<li\b[^>]*>#i', '- ', $withLinks);
		$withBreaks = (string) preg_replace(['#<br\s*/?>|</(li|tr)>#i', '#</(p|div|ul|h[1-6])>#i'], ["\n", "\n\n"], $withBullets);

		$text = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5);

		// A blank line between blocks only, since the markup's own newlines and indents add more
		$lines = (string) preg_replace('/[ \t]*\n[ \t]*/', "\n", $text);
		return trim((string) preg_replace('/\n{3,}/', "\n\n", $lines));
	}

	private function emptyToNull(?string $value): ?string
	{
		return $value === null || $value === '' ? null : $value;
	}

	private function recordRenderError(Email $email, string $fieldLabel, PhpException $phpException, string &$error): void
	{
		$error = Craft::t(Plugin::HANDLE, 'error.failedToRenderField', [
			'field' => $fieldLabel,
			'email' => $email->name ?? '',
			'message' => $phpException->getMessage(),
		]);
		Craft::error($error, Plugin::HANDLE);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function modelFromRow(array $row): Email
	{
		$recipientTypeRaw = $row['recipientType'] ?? null;
		if (! is_string($recipientTypeRaw) || $recipientTypeRaw === '') {
			$row['recipientType'] = EmailRecord::TYPE_CUSTOMER;
		}

		$languageRaw = $row['language'] ?? null;
		if (! is_string($languageRaw) || $languageRaw === '') {
			$row['language'] = EmailRecord::LOCALE_ORDER_LANGUAGE;
		}

		$toRaw = $row['to'] ?? null;
		$bccRaw = $row['bcc'] ?? null;
		$ccRaw = $row['cc'] ?? null;
		$orderConditionRaw = $row['orderCondition'] ?? null;
		unset($row['to'], $row['bcc'], $row['cc'], $row['orderCondition']);

		Typecast::properties(Email::class, $row);
		$email = new Email($row);
		$email->setTo(is_scalar($toRaw) ? (string) $toRaw : null);
		$email->setBcc(is_scalar($bccRaw) ? (string) $bccRaw : null);
		$email->setCc(is_scalar($ccRaw) ? (string) $ccRaw : null);
		$email->setOrderCondition(is_string($orderConditionRaw) ? $orderConditionRaw : null);

		return $email;
	}
}

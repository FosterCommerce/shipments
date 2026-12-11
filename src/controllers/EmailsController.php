<?php

declare(strict_types=1);

namespace fostercommerce\shipments\controllers;

use Craft;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\HtmlPurifier;
use craft\web\Controller;
use fostercommerce\shipments\base\ControllerBodyParamsTrait;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\enums\Status;
use fostercommerce\shipments\models\Email;
use fostercommerce\shipments\models\ShipmentEmailContext;
use fostercommerce\shipments\Plugin;
use fostercommerce\shipments\records\Email as EmailRecord;
use Symfony\Component\Mime\Address;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * CP CRUD, preview and test sends for shipment notification emails.
 */
class EmailsController extends Controller
{
	use ControllerBodyParamsTrait;

	public function actionIndex(): Response
	{
		$this->requirePermission(Plugin::PERMISSION_MANAGE_EMAILS);

		$plugin = Plugin::getInstance();

		return $this->renderTemplate(Plugin::HANDLE . '/settings/emails/index', [
			'emails' => $plugin->emails->getAllEmails(),
			'tokenLabels' => array_merge(...array_values($plugin->emails->getTokenGroups())),
		]);
	}

	/**
	 * @throws NotFoundHttpException
	 */
	public function actionEdit(?int $id = null, ?Email $email = null): Response
	{
		$this->requirePermission(Plugin::PERMISSION_MANAGE_EMAILS);

		$plugin = Plugin::getInstance();

		if (! $email instanceof Email) {
			if ($id !== null) {
				$loaded = $plugin->emails->getEmailById($id);
				if (! $loaded instanceof Email) {
					throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.emailNotFound'));
				}

				$email = $loaded;
			} else {
				$email = new Email();
			}
		}

		$statusBindings = $email->id !== null
			? $plugin->transitionEmails->findBindingsForEmailId($email->id)
			: [];

		return $this->renderTemplate(Plugin::HANDLE . '/settings/emails/_edit', [
			'email' => $email,
			'tokenGroups' => $plugin->emails->getTokenGroups(),
			'languageOptions' => Email::languageOptions(),
			// The newest shipment, so the preview shows real data without a choice first
			'previewShipment' => static::currentUser()?->can(Plugin::PERMISSION_VIEW) === true
				? Shipment::find()->status(null)->orderBy([
					'elements.id' => SORT_DESC,
				])->one()
				: null,
			'recipientTypes' => [
				EmailRecord::TYPE_CUSTOMER => Craft::t(Plugin::HANDLE, 'emails.recipientType.customer'),
				EmailRecord::TYPE_CUSTOM => Craft::t(Plugin::HANDLE, 'emails.recipientType.custom'),
			],
			'statusOptions' => Status::labelMap(),
			'statusBindings' => $statusBindings,
			'title' => $email->id === null
				? Craft::t(Plugin::HANDLE, 'emails.createNew')
				: (string) $email->name,
		]);
	}

	/**
	 * @throws BadRequestHttpException
	 * @throws NotFoundHttpException
	 */
	public function actionSave(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_MANAGE_EMAILS);

		$plugin = Plugin::getInstance();
		$email = $this->emailFromRequest();

		if ($email->hasErrors() || ! $plugin->emails->saveEmail($email)) {
			Craft::$app->getSession()->setError(Craft::t(Plugin::HANDLE, 'error.couldNotSaveEmail'));
			Craft::$app->getUrlManager()->setRouteParams([
				'email' => $email,
			]);
			return null;
		}

		$statusRaw = $this->request->getBodyParam('statusBindings', []);
		$statusCodes = is_array($statusRaw) ? array_values(array_filter($statusRaw, 'is_string')) : [];

		if ($email->id !== null) {
			$plugin->transitionEmails->saveBindingsForEmailId($email->id, $statusCodes);
		}

		Craft::$app->getSession()->setNotice(Craft::t(Plugin::HANDLE, 'emails.saved'));
		return $this->redirectToPostedUrl($email);
	}

	/**
	 * Renders the form's unsaved email for the chosen shipment, so the editor can check it before saving.
	 *
	 * @throws BadRequestHttpException
	 * @throws NotFoundHttpException
	 * @throws ForbiddenHttpException
	 */
	public function actionPreview(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_MANAGE_EMAILS);

		$email = $this->emailFromRequest();
		if ($email->hasErrors()) {
			return $this->asFailure(implode(' ', $email->getFirstErrors()));
		}

		$error = '';
		try {
			$context = $this->previewContext();
			$message = Plugin::getInstance()->emails->compose($email, $context, $error);
		} catch (BadRequestHttpException $badRequestHttpException) {
			return $this->asFailure($badRequestHttpException->getMessage());
		}

		if ($message === null) {
			return $this->asFailure($error);
		}

		$mailSettings = App::mailSettings();
		$symfonyEmail = $message->getSymfonyEmail();

		return $this->asJson([
			'to' => implode(', ', array_map(static fn (Address $address): string => $address->toString(), $symfonyEmail->getTo())),
			'subject' => $symfonyEmail->getSubject(),
			'from' => App::parseEnv((string) $mailSettings->fromName) . ' <' . App::parseEnv((string) $mailSettings->fromEmail) . '>',
			'html' => (string) $symfonyEmail->getHtmlBody(),
			'notice' => $this->orderNotMatchedNotice($email, $context),
		]);
	}

	/**
	 * Sends the form's unsaved email for the chosen shipment to the signed-in user.
	 *
	 * @throws BadRequestHttpException
	 * @throws NotFoundHttpException
	 * @throws ForbiddenHttpException
	 */
	public function actionSendTest(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_MANAGE_EMAILS);

		$email = $this->emailFromRequest();
		/** @var User $currentUser */
		$currentUser = Craft::$app->getUser()->getIdentity();
		if ($email->hasErrors()) {
			return $this->asFailure(implode(' ', $email->getFirstErrors()));
		}

		try {
			$context = $this->previewContext();
		} catch (BadRequestHttpException $badRequestHttpException) {
			return $this->asFailure($badRequestHttpException->getMessage());
		}

		$error = '';
		$message = Plugin::getInstance()->emails->compose($email, $context, $error);

		if ($message === null) {
			return $this->asFailure($error !== '' ? $error : Craft::t(Plugin::HANDLE, 'emails.testNotSent'));
		}

		// Send only to the editor, never to the shipment's customer
		$message->setTo((string) $currentUser->email);
		$message->setCc([]);
		$message->setBcc([]);

		if (! Craft::$app->getMailer()->send($message)) {
			return $this->asFailure(Craft::t(Plugin::HANDLE, 'emails.testNotSent'));
		}

		return $this->asSuccess(Craft::t(Plugin::HANDLE, 'emails.testSent', [
			'email' => $currentUser->email,
		]), [
			'notice' => $this->orderNotMatchedNotice($email, $context),
		]);
	}

	/**
	 * Copies an email and its triggers, disabled, so the copy doesn't send twice.
	 *
	 * @throws BadRequestHttpException
	 * @throws NotFoundHttpException
	 */
	public function actionDuplicate(): Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_MANAGE_EMAILS);

		$plugin = Plugin::getInstance();
		$idInput = $this->request->getRequiredBodyParam('id');
		$original = is_numeric($idInput) ? $plugin->emails->getEmailById((int) $idInput) : null;
		if (! $original instanceof Email) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.emailNotFound'));
		}

		$copy = clone $original;
		$copy->id = null;
		$copy->uid = null;
		$copy->enabled = false;
		$copy->name = Craft::t(Plugin::HANDLE, 'emails.copyName', [
			'name' => $original->name,
		]);
		$plugin->emails->saveEmail($copy, false);
		$plugin->transitionEmails->saveBindingsForEmailId((int) $copy->id, $plugin->transitionEmails->findBindingsForEmailId((int) $original->id));

		Craft::$app->getSession()->setNotice(Craft::t(Plugin::HANDLE, 'emails.duplicated'));

		return $this->redirect($copy->getCpEditUrl());
	}

	/**
	 * @throws BadRequestHttpException
	 */
	public function actionDelete(): Response
	{
		$this->requirePostRequest();
		$this->requireAcceptsJson();
		$this->requirePermission(Plugin::PERMISSION_MANAGE_EMAILS);

		$plugin = Plugin::getInstance();

		$idInput = $this->request->getRequiredBodyParam('id');
		if (! is_numeric($idInput)) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'error.invalidEmailId'));
		}

		$id = (int) $idInput;

		if (! $plugin->emails->deleteEmailById($id)) {
			return $this->asJson([
				'success' => false,
				'error' => Craft::t(Plugin::HANDLE, 'error.emailNotDeleted'),
			]);
		}

		return $this->asJson([
			'success' => true,
		]);
	}

	/**
	 * @throws BadRequestHttpException
	 * @throws NotFoundHttpException
	 */
	private function emailFromRequest(): Email
	{
		$plugin = Plugin::getInstance();

		$idInput = $this->request->getBodyParam('id');
		if ($idInput !== null && $idInput !== '' && ! is_numeric($idInput)) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'error.invalidEmailId'));
		}

		$existing = is_numeric($idInput) ? $plugin->emails->getEmailById((int) $idInput) : null;
		// Not found rather than a new email, since another person may have deleted it
		if (is_numeric($idInput) && ! $existing instanceof Email) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.emailNotFound'));
		}

		$email = $existing ?? new Email();
		$savedTwigFields = $this->twigFields($email);

		$email->name = $this->bodyString('name') ?? (string) $email->name;
		$email->subject = $this->bodyString('subject') ?? (string) $email->subject;
		// Purified, since the sent email prints it unescaped
		$body = $this->bodyString('body');
		$email->body = $body === null ? null : $this->restoreLinkTokens(HtmlPurifier::process($body));

		$email->recipientType = $this->bodyString('recipientType') ?? $email->recipientType;
		$email->setTo($this->bodyString('to'));
		$email->setBcc($this->bodyString('bcc'));
		$email->setCc($this->bodyString('cc'));

		$email->replyTo = $this->bodyString('replyTo');
		$email->enabled = (bool) $this->request->getBodyParam('enabled', $email->enabled);
		$email->templatePath = $this->bodyString('templatePath');
		$email->plainTextTemplatePath = $this->bodyString('plainTextTemplatePath');
		$email->language = $this->bodyString('language') ?? $email->language;
		$orderCondition = $this->request->getBodyParam('orderCondition');
		$email->setOrderCondition(is_array($orderCondition) ? $orderCondition : null);

		// Checked here as well as on save, since an invalid language fails the preview
		$email->validate(['language'], false);

		// Admin-only, since Twig and environment variables can read Craft's config and secrets
		if (static::currentUser()?->admin !== true) {
			foreach ($this->twigFields($email) as $attribute => $value) {
				$changed = trim((string) $value) !== trim((string) $savedTwigFields[$attribute]);
				$usesTwig = preg_match('/\{[{%#]/', (string) $value) === 1;
				// Recipients pass through parseEnv, which expands $VAR, ${VAR} and @alias
				$usesEnv = $attribute !== 'subject' && App::parseEnv((string) $value) !== (string) $value;
				if ($changed && ($usesTwig || $usesEnv)) {
					$email->addError($attribute, Craft::t(Plugin::HANDLE, 'error.twigAdminOnly'));
				}
			}
		}

		return $email;
	}

	/**
	 * Decodes tokens in link URLs, since the purifier percent-encodes their braces and colons. Decodes only token characters, so the purified markup stays intact.
	 */
	private function restoreLinkTokens(string $html): string
	{
		return (string) preg_replace_callback(
			'/href="[^"]*"/',
			static fn (array $hrefMatches): string => (string) preg_replace_callback(
				'/%7B([a-zA-Z]+(?:(?::|%3A)[a-zA-Z0-9_-]+)+)%7D/i',
				static fn (array $tokenMatches): string => '{' . str_ireplace('%3A', ':', $tokenMatches[1]) . '}',
				$hrefMatches[0],
			),
			$html,
		);
	}

	/**
	 * @return array<string, string|null> the fields that render Twig, by attribute
	 */
	private function twigFields(Email $email): array
	{
		return [
			'subject' => $email->subject,
			'to' => $email->getTo(false),
			'cc' => $email->getCc(false),
			'bcc' => $email->getBcc(false),
			'replyTo' => $email->replyTo,
		];
	}

	/**
	 * Null when the preview order matches the email's Match order rules.
	 */
	private function orderNotMatchedNotice(Email $email, ShipmentEmailContext $context): ?string
	{
		return $email->getOrderCondition()->matchElement($context->order) ? null : Craft::t(Plugin::HANDLE, 'emails.previewOrderNotMatched');
	}

	/**
	 * @throws BadRequestHttpException
	 * @throws ForbiddenHttpException
	 */
	private function previewContext(): ShipmentEmailContext
	{
		$plugin = Plugin::getInstance();
		$shipmentIds = $this->request->getBodyParam('previewShipmentId');
		$shipmentId = is_array($shipmentIds) ? reset($shipmentIds) : $shipmentIds;
		$shipment = is_numeric($shipmentId) ? $plugin->shipments->findById((int) $shipmentId) : null;
		$order = $shipment === null ? null : $plugin->shipments->loadOrder($shipment->orderId);

		if ($shipment === null || $order === null) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'emails.choosePreviewShipment'));
		}

		/** @var User $currentUser */
		$currentUser = static::currentUser();
		if (! $shipment->canView($currentUser)) {
			throw new ForbiddenHttpException();
		}

		return new ShipmentEmailContext(
			shipment: $shipment,
			order: $order,
			toCode: $shipment->getStatusEnum(),
			user: $currentUser,
			delivery: $plugin->deliveries->getLatestForShipment((int) $shipment->id),
		);
	}
}

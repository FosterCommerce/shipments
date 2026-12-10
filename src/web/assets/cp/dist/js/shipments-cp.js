/* Shipments plugin: CP JS. Initializes these features:
 *   1. Remove-shipment button on each shipment card in the order-edit tab.
 *   2. Staging-group creation flow (add/remove groups, live remaining recompute, save-gating).
 *   3. Integration-references repeater on the shipment edit page.
 *   4. Provider-panel visibility on the integration edit page.
 *
 * Each feature looks for its own root element; if absent, that feature is skipped. This means
 * the same bundle can register for any page and self-select which features to wire.
 */
(function ($) {
	'use strict';

	// Mark Commerce's outer `<form id="main-form">` as clean. Our staging-qty inputs and the
	// requires-shipping hidden input live inside it, so changing them dirties Craft's
	// `data-confirm-unload` snapshot and triggers the browser's leave-page dialog. After our
	// AJAX writes succeed (or before we reload), the form genuinely matches the server again,
	// so re-snapshot the serialized value.
	function markMainFormClean() {
		const $mainForm = $('#main-form');
		if ($mainForm.length) {
			$mainForm.data('initialSerializedValue', $mainForm.serialize());
		}
	}

	document.addEventListener('DOMContentLoaded', function () {
		initRemoveShipmentButtons();
		initStagingGroups();
		initStatusNote();
		initManualTracking();
		initLineItemsEditor();
		initPushIntegrationButtons();
		initIntegrationProviderPanels();
		initCarrierMappings();
		initShipDateAutosave();
		initDeliveryMethod();
		initCreateDeliveryButton();
		initCopyDeliveryResponse();
		initPackageShowAll();
		initSettingsAddRuleButtons();
	});

	function initShipDateAutosave() {
		let saveTimer = null;

		// Listen on the Rates container, since saving the date replaces the input
		// Wait for a pause, since typing a date fires change on each digit
		$('#delivery').on('change', '[data-shipments-ship-date]', function () {
			clearTimeout(saveTimer);
			saveTimer = setTimeout(() => saveShipDate($(this)), 1000);
		});
		$('#delivery').on('focusout', '[data-shipments-ship-date]', function () {
			if (saveTimer !== null) {
				saveShipDate($(this));
			}
		});

		async function saveShipDate($date) {
			clearTimeout(saveTimer);
			saveTimer = null;
			const $buttons = $('#main-form, #delivery').find('button[type="submit"], input[type="submit"]').filter(':enabled');
			$buttons.prop('disabled', true);
			$date.prop('disabled', true);
			$date.siblings('.shipment-ship-date-spinner').removeClass('invisible');

			try {
				const response = await Craft.sendActionRequest('POST', 'shipments/shipments/save-ship-date', {
					data: {id: $date.data('shipments-ship-date'), dateScheduledShip: $date.val()},
				});
				$('#delivery').html(response.data.deliveryHtml);
				initDeliveryMethod();
			} catch (error) {
				$date.val($date.prop('defaultValue'));
				$date.prop('disabled', false);
				$date.siblings('.shipment-ship-date-spinner').addClass('invisible');
				Craft.cp.displayError(error?.response?.data?.message || Craft.t('shipments', 'shipmentEdit.couldNotSaveShipDate'));
			} finally {
				$buttons.prop('disabled', false);
			}
		}
	}

	// Long item and package lists show their first rows until expanded
	function initPackageShowAll() {
		document.querySelectorAll('.shipments-package-show-all').forEach(showAllButton => {
			showAllButton.addEventListener('click', () => {
				const overflow = showAllButton.previousElementSibling;
				overflow.classList.toggle('hidden');
				[showAllButton.textContent, showAllButton.dataset.showFewer] = [showAllButton.dataset.showFewer, showAllButton.textContent];
			});
		});
	}

	function initCopyDeliveryResponse() {
		document.querySelectorAll('.shipment-copy-response').forEach(link => {
			link.addEventListener('click', async event => {
				event.preventDefault();
				try {
					await navigator.clipboard.writeText(link.dataset.response);
					Craft.cp.displayNotice(Craft.t('shipments', 'delivery.responseCopied'));
				} catch (error) {
					Craft.cp.displayError(Craft.t('shipments', 'delivery.couldNotCopyResponse'));
				}
			});
		});
	}

	function initDeliveryMethod() {
		const form = document.getElementById('shipment-delivery-select-method');
		if (!form) {
			return;
		}
		const radios = Array.from(document.querySelectorAll('input[form="shipment-delivery-select-method"][name="method"]'));
		const status = document.getElementById('shipment-method-status');
		const prepared = document.getElementById('shipment-prepared-details');
		let saved = radios.find(radio => radio.checked)?.value;
		radios.forEach(radio => radio.addEventListener('change', async function () {
			const controls = Array.from(document.querySelectorAll('#delivery input, #delivery button, #main-form button[type="submit"]'));
			const enabled = controls.filter(control => !control.disabled);
			enabled.forEach(control => { control.disabled = true; });
			status.classList.remove('hidden');
			prepared.setAttribute('aria-busy', 'true');
			prepared.style.opacity = '0.5';
			try {
				const response = await Craft.sendActionRequest('POST', 'shipments/deliveries/select-method', {
					data: {id: form.elements.id.value, method: radio.value},
				});
				prepared.innerHTML = response.data.html;
				saved = radio.value;
				const bookButton = document.querySelector('button[form="shipment-delivery-create"]');
				if (bookButton) {
					bookButton.textContent = Craft.t('shipments', 'delivery.bookWith', {carrier: radio.dataset.carrier});
				}
			} catch (error) {
				radios.forEach(input => { input.checked = input.value === saved; });
				Craft.cp.displayError(error?.response?.data?.message || Craft.t('shipments', 'delivery.couldNotSaveMethod'));
			} finally {
				enabled.forEach(control => { control.disabled = false; });
				status.classList.add('hidden');
				prepared.removeAttribute('aria-busy');
				prepared.style.opacity = '';
			}
		}));
	}

	function initCreateDeliveryButton() {
		const form = document.getElementById('shipment-delivery-create');
		const button = document.querySelector('button[form="shipment-delivery-create"]');
		if (!form || !button) {
			return;
		}

		let submitting = false;
		form.addEventListener('submit', event => {
			if (submitting) {
				event.preventDefault();
				return;
			}

			submitting = true;
			const currentButton = document.querySelector('button[form="shipment-delivery-create"]');
			currentButton.disabled = true;
			currentButton.classList.add('disabled');
			currentButton.setAttribute('aria-disabled', 'true');
		});
	}

	function initPushIntegrationButtons() {
		document.querySelectorAll('.shipments-push-integration').forEach(function (pushButton) {
			pushButton.addEventListener('click', function () {
				pushButton.disabled = true;

				Craft.sendActionRequest('POST', 'shipments/shipments/push', {
					data: {
						id: pushButton.getAttribute('data-shipment-id'),
						integrationId: pushButton.getAttribute('data-integration-id'),
					},
				}).then(function () {
					markMainFormClean();
					window.location.reload();
				}).catch(function (error) {
					pushButton.disabled = false;
					const errorBody = error?.response?.data ?? {};
					Craft.cp.displayError(errorBody.message || errorBody.error || 'Unable to push shipment.');
				});
			});
		});
	}

	function initManualTracking() {
		document.querySelector('.shipments-show-manual-tracking')?.addEventListener('click', function () {
			document.getElementById('shipments-manual-tracking').classList.remove('hidden');
			document.getElementById('carrier').focus();
		});
	}

	// The note and Suppress emails apply to a status change, so they show only once the status differs
	function initStatusNote() {
		const statusSelect = document.querySelector('select[data-saved-status]');
		if (!statusSelect) {
			return;
		}
		const statusNote = document.getElementById('statusMessage');
		const suppressEmails = document.querySelector('.shipments-suppress-emails');
		const emailingStatuses = JSON.parse(statusSelect.dataset.emailingStatuses);
		statusSelect.addEventListener('change', function () {
			const isChanged = statusSelect.value !== statusSelect.dataset.savedStatus;
			const sendsEmail = isChanged && emailingStatuses.includes(statusSelect.value);
			statusNote.classList.toggle('hidden', !isChanged);
			suppressEmails.classList.toggle('hidden', !sendsEmail);
			if (!sendsEmail) {
				document.getElementById('suppressEmails').checked = false;
			}
		});
	}

	// The page's Save applies quantities, so the card's button shows once one changes and submits the page
	function initLineItemsEditor() {
		const saveButton = document.getElementById('shipments-save-line-items');
		const editor = document.getElementById('shipments-line-items-editor');
		if (!saveButton || !editor) {
			return;
		}

		editor.addEventListener('input', function () {
			const isChanged = Array.from(editor.querySelectorAll('input.shipments-line-item-qty')).some(function (qtyInput) {
				return qtyInput.value !== qtyInput.defaultValue;
			});
			saveButton.classList.toggle('hidden', !isChanged);
		});

		saveButton.addEventListener('click', function () {
			Craft.cp.submitPrimaryForm();
		});
	}

	function initSettingsAddRuleButtons() {
		const pairs = [
			['shipments-add-rule', '.shipments-new-rule-pane'],
			['shipments-add-category-rule', '.shipments-new-category-rule-pane'],
		];
		pairs.forEach(function (pair) {
			const button = document.getElementById(pair[0]);
			const pane = document.querySelector(pair[1]);
			if (!button || !pane) {
				return;
			}
			button.addEventListener('click', function () {
				pane.classList.remove('hidden');
				button.classList.add('hidden');
			});
		});
	}

	function initRemoveShipmentButtons() {
		document.querySelectorAll('.shipments-remove-shipment').forEach(function (removeButton) {
			removeButton.addEventListener('click', function () {
				const shipmentId = removeButton.getAttribute('data-shipment-id');
				const shipmentReference = removeButton.getAttribute('data-reference') || shipmentId;
				const confirmMessage = Craft.t(
					'shipments',
					'shipmentEdit.deleteConfirmWithReference',
					{ reference: shipmentReference }
				);
				if (!confirm(confirmMessage)) {
					return;
				}

				Craft.sendActionRequest('POST', 'shipments/shipments/delete', {
					data: { id: shipmentId },
				}).then(function (response) {
					const responseBody = response?.data ?? {};
					if (responseBody.success) {
						window.location.reload();
					} else {
						alert(responseBody.error || Craft.t('shipments', 'error.deleteFailed'));
					}
				}).catch(function (error) {
					const errorBody = error?.response?.data ?? {};
					alert(errorBody.error || Craft.t('shipments', 'error.deleteFailed'));
				});
			});
		});
	}

	function initStagingGroups() {
		const stagingContainer = document.getElementById('shipments-staging-groups');
		const addGroupButton = document.getElementById('shipments-add-group');
		const saveButton = document.getElementById('shipments-save-button');
		const stagingStatus = document.getElementById('shipments-staging-status');
		if (!stagingContainer || !saveButton) {
			return;
		}

		const remainingByLineItem = {};
		stagingContainer.querySelectorAll('.shipments-staging-group[data-group-index="0"] tr[data-line-item-id]').forEach(function (row) {
			const lineItemId = row.getAttribute('data-line-item-id');
			remainingByLineItem[lineItemId] = parseInt(row.getAttribute('data-remaining-qty'), 10) || 0;
		});

		function renumberGroups() {
			const groups = stagingContainer.querySelectorAll('.shipments-staging-group');
			groups.forEach(function (groupElement, groupIndex) {
				groupElement.setAttribute('data-group-index', groupIndex);
				groupElement.querySelector('.shipments-staging-group-header').classList.toggle('hidden', groups.length <= 1);
			});
		}

		function quantityOf(qtyInput) {
			const parsed = parseInt(qtyInput.value, 10);
			return isNaN(parsed) || parsed < 0 ? 0 : parsed;
		}

		function recompute() {
			let leftToPlace = 0;
			let overPlaced = 0;
			Object.keys(remainingByLineItem).forEach(function (lineItemId) {
				const qtyInputs = stagingContainer.querySelectorAll('input.shipments-staging-qty[data-line-item-id="' + lineItemId + '"]');
				let placed = 0;
				qtyInputs.forEach(function (qtyInput) {
					placed += quantityOf(qtyInput);
				});
				const required = remainingByLineItem[lineItemId];
				leftToPlace += Math.max(0, required - placed);
				overPlaced += Math.max(0, placed - required);
				qtyInputs.forEach(function (qtyInput) {
					qtyInput.classList.toggle('error', placed > required);
				});
			});

			const shipmentCount = [...stagingContainer.querySelectorAll('.shipments-staging-group')].filter(function (groupElement) {
				return [...groupElement.querySelectorAll('input.shipments-staging-qty')].some(function (qtyInput) {
					return quantityOf(qtyInput) > 0;
				});
			}).length;
			// Placing too many blocks the create; leaving some for later only gets a note
			stagingStatus.classList.toggle('shipments-staging-status-error', overPlaced > 0);
			if (overPlaced > 0) {
				stagingStatus.textContent = Craft.t('shipments', 'orderTab.staging.overPlaced', { count: overPlaced });
			} else if (leftToPlace > 0) {
				stagingStatus.textContent = Craft.t('shipments', 'orderTab.staging.leftToPlace', { count: leftToPlace });
			} else {
				stagingStatus.textContent = '';
			}
			// Adding to an existing shipment saves rather than creates
			const addsToExisting = [...stagingContainer.querySelectorAll('.shipments-staging-target-select')].some(function (targetSelect) {
				return targetSelect.value !== '';
			});
			saveButton.textContent = Craft.t('shipments', addsToExisting ? 'orderTab.staging.saveCount' : 'orderTab.staging.createCount', { count: shipmentCount });
			saveButton.disabled = overPlaced > 0 || shipmentCount === 0;
		}

		function buildGroupHeader(groupElement) {
			const headerElement = document.createElement('div');
			headerElement.className = 'shipments-card-header shipments-staging-group-header';

			const removeButton = document.createElement('button');
			removeButton.type = 'button';
			removeButton.className = 'btn small shipments-remove-group';
			removeButton.textContent = Craft.t('shipments', 'orderTab.staging.removeGroup');
			removeButton.addEventListener('click', function () {
				groupElement.remove();
				renumberGroups();
				recompute();
			});
			headerElement.appendChild(removeButton);

			return headerElement;
		}

		function buildStagingRow(sourceRow, groupIndex) {
			const lineItemId = sourceRow.getAttribute('data-line-item-id');
			const remaining = remainingByLineItem[lineItemId];

			const newRow = document.createElement('tr');
			newRow.setAttribute('data-line-item-id', lineItemId);
			newRow.setAttribute('data-remaining-qty', String(remaining));

			// The item cell was rendered and escaped by Twig, so a clone needs no HTML parsing
			newRow.appendChild(sourceRow.children[0].cloneNode(true));

			const qtyCell = document.createElement('td');
			qtyCell.className = 'shipments-staging-qty-cell';
			const qtyInput = document.createElement('input');
			qtyInput.type = 'number';
			qtyInput.className = 'text shipments-staging-qty';
			qtyInput.min = '0';
			qtyInput.max = String(remaining);
			qtyInput.step = '1';
			qtyInput.value = '0';
			qtyInput.setAttribute('data-line-item-id', lineItemId);
			qtyInput.setAttribute('aria-label', sourceRow.querySelector('input.shipments-staging-qty').getAttribute('aria-label'));
			const ofRemaining = document.createElement('span');
			ofRemaining.className = 'light';
			ofRemaining.textContent = ' ' + Craft.t('shipments', 'orderTab.staging.ofRemaining', { count: remaining });
			qtyCell.append(qtyInput, ofRemaining);
			newRow.appendChild(qtyCell);

			return newRow;
		}

		function buildGroupTable(groupIndex) {
			const tableElement = document.createElement('table');
			tableElement.className = 'data fullwidth shipments-card-line-items';

			const tbody = document.createElement('tbody');
			stagingContainer.querySelectorAll('.shipments-staging-group[data-group-index="0"] tr[data-line-item-id]').forEach(function (sourceRow) {
				tbody.appendChild(buildStagingRow(sourceRow, groupIndex));
			});
			tableElement.appendChild(tbody);

			return tableElement;
		}

		function addGroup() {
			const groupIndex = stagingContainer.querySelectorAll('.shipments-staging-group').length;
			const groupElement = document.createElement('div');
			groupElement.className = 'shipments-card shipments-card-new shipments-staging-group';
			groupElement.setAttribute('data-group-index', groupIndex);

			const sourceTarget = stagingContainer.querySelector('.shipments-staging-target');
			if (sourceTarget) {
				const targetRow = sourceTarget.cloneNode(true);
				const targetSelect = targetRow.querySelector('select');
				targetSelect.value = '';
				targetSelect.id = 'shipments-staging-target-' + groupIndex;
				targetRow.querySelector('label').htmlFor = targetSelect.id;
				groupElement.appendChild(targetRow);
			}
			groupElement.appendChild(buildGroupHeader(groupElement));
			groupElement.appendChild(buildGroupTable(groupIndex));

			stagingContainer.appendChild(groupElement);
			renumberGroups();
			recompute();
		}

		if (addGroupButton) {
			addGroupButton.addEventListener('click', addGroup);
		}

		stagingContainer.addEventListener('input', function (event) {
			if (event.target && event.target.classList.contains('shipments-staging-qty')) {
				recompute();
			}
		});
		stagingContainer.addEventListener('change', function (event) {
			if (event.target && event.target.classList.contains('shipments-staging-target-select')) {
				recompute();
			}
		});

		stagingContainer.querySelectorAll('.shipments-staging-group').forEach(function (groupElement) {
			const removeButton = groupElement.querySelector('.shipments-remove-group');
			if (!removeButton) {
				return;
			}
			removeButton.addEventListener('click', function () {
				groupElement.remove();
				renumberGroups();
				recompute();
			});
		});

		const createForm = document.getElementById('shipments-create-form');
		let createModal = null;
		document.getElementById('shipments-open-create').addEventListener('click', function () {
			if (createModal) {
				createModal.show();
			} else {
				// Hidden in the tab until the modal shows it
				createForm.classList.remove('hidden');
				createModal = new Garnish.Modal(createForm);
			}
		});
		document.getElementById('shipments-cancel-create').addEventListener('click', function () {
			createModal.hide();
		});
		saveButton.addEventListener('click', function () {
			if (saveButton.disabled) {
				return;
			}
			saveButton.disabled = true;

			const payload = { orderId: createForm ? createForm.getAttribute('data-order-id') : null, groups: {} };
			stagingContainer.querySelectorAll('.shipments-staging-group').forEach(function (groupElement) {
				const groupIndex = groupElement.getAttribute('data-group-index');
				payload.groups[groupIndex] = {};
				const targetSelect = groupElement.querySelector('.shipments-staging-target-select');
				if (targetSelect && targetSelect.value !== '') {
					payload.groups[groupIndex].shipmentId = targetSelect.value;
				}
				groupElement.querySelectorAll('input.shipments-staging-qty').forEach(function (qtyInput) {
					payload.groups[groupIndex][qtyInput.getAttribute('data-line-item-id')] = qtyInput.value;
				});
			});

			Craft.sendActionRequest('POST', 'shipments/shipments/create-shipment', {
				data: payload,
			}).then(function (response) {
				const responseBody = response?.data ?? {};
				if (responseBody.message) {
					Craft.cp.displayNotice(responseBody.message);
				}
				markMainFormClean();
				window.location.reload();
			}).catch(function (error) {
				saveButton.disabled = false;
				const errorBody = error?.response?.data ?? {};
				Craft.cp.displayError(errorBody.message || Craft.t('shipments', 'error.couldNotSaveShipments'));
			});
		});

		renumberGroups();
		recompute();
	}

	// Order requires shipping lightswitch.
	// The lightswitchField's `toggle` / `reverseToggle` options handle showing/hiding the
	// dependent panes natively. This handler is only responsible for persisting the new state:
	// AJAX POST to set-active or set-ignored. On flip-off, prompts for confirmation first and
	// reverts the visual toggle on cancel. Shipments are left intact either way.
	const requiresShippingPane = document.querySelector('[data-shipments-requires-shipping]');
	if (requiresShippingPane) {
		const lightswitchEl = requiresShippingPane.querySelector('.lightswitch');
		if (lightswitchEl) {
			// Craft's turnOn/turnOff skip their change event when passed `true`. Reverting with
			// `toggle()` fires one, which re-enters this handler and prompts again.
			const revertSwitchTo = function (wasOn) {
				const lightswitch = $(lightswitchEl).data('lightswitch');
				if (wasOn) {
					lightswitch.turnOn(true);
				} else {
					lightswitch.turnOff(true);
				}
			};

			// Craft's `Craft.LightSwitch.onChange()` triggers `change` on the lightswitch
			// element itself (jQuery event), not on the hidden input. Bind via jQuery to match.
			$(lightswitchEl).on('change', function () {
				if (lightswitchEl.classList.contains('disabled') || lightswitchEl.classList.contains('noteditable')) {
					return;
				}

				const wasOn = requiresShippingPane.getAttribute('data-switch-on') === '1';

				if (wasOn) {
					if (!window.confirm(Craft.t('shipments', 'orderTab.requiresShippingOffConfirm'))) {
						revertSwitchTo(wasOn);
						return;
					}
				}

				const orderId = requiresShippingPane.getAttribute('data-order-id');
				const actionPath = wasOn
					? 'shipments/tracked-orders/set-ignored'
					: 'shipments/tracked-orders/set-active';

				Craft.sendActionRequest('POST', actionPath, {
					data: { orderId: orderId },
				}).then(function (response) {
					const responseBody = response?.data ?? {};
					requiresShippingPane.setAttribute('data-switch-on', wasOn ? '0' : '1');
					markMainFormClean();
					if (responseBody.message) {
						Craft.cp.displayNotice(responseBody.message);
					}
				}).catch(function (error) {
					revertSwitchTo(wasOn);
					const errorBody = error?.response?.data ?? {};
					Craft.cp.displayError(errorBody.message || Craft.t('shipments', 'error.couldNotUpdateOrder'));
				});
			});
		}
	}

	// Restore trashed shipments.
	// Surfaces only when the order has trashed shipments AND the toggle is on. POSTs to the
	// restore action and reloads on success so the existing-shipments list reflects the
	// restored rows and the trashed-count drops.
	// Ignore items and Stop ignoring post for the order, then reload so the tab and Attention count update
	document.querySelectorAll('[data-shipments-tracked-action]').forEach(function (actionButton) {
		actionButton.addEventListener('click', function () {
			if (actionButton.dataset.confirm && !window.confirm(actionButton.dataset.confirm)) {
				return;
			}
			actionButton.disabled = true;
			Craft.sendActionRequest('POST', actionButton.dataset.shipmentsTrackedAction, {
				data: { orderId: actionButton.dataset.orderId },
			}).then(function (response) {
				if (response?.data?.message) {
					Craft.cp.displayNotice(response.data.message);
				}
				markMainFormClean();
				window.location.reload();
			}).catch(function (error) {
				actionButton.disabled = false;
				Craft.cp.displayError(error?.response?.data?.message || Craft.t('shipments', 'error.couldNotUpdateOrder'));
			});
		});
	});

	const restorePane = document.querySelector('[data-shipments-restore-pane]');
	const restoreButton = document.getElementById('shipments-restore-button');
	if (restorePane && restoreButton) {
		restoreButton.addEventListener('click', function () {
			restoreButton.disabled = true;
			Craft.sendActionRequest('POST', 'shipments/tracked-orders/restore-shipments', {
				data: { orderId: restorePane.getAttribute('data-order-id') },
			}).then(function (response) {
				const responseBody = response?.data ?? {};
				if (responseBody.message) {
					Craft.cp.displayNotice(responseBody.message);
				}
				markMainFormClean();
				window.location.reload();
			}).catch(function (error) {
				restoreButton.disabled = false;
				const errorBody = error?.response?.data ?? {};
				Craft.cp.displayError(errorBody.message || Craft.t('shipments', 'error.couldNotRestoreShipments'));
			});
		});
	}

	function initIntegrationProviderPanels() {
		const providerSelect = document.getElementById('provider');
		if (!providerSelect) {
			return;
		}

		const panels = document.querySelectorAll('.shipments-provider-panel');
		const providerTabLink = document.querySelector('#tab-provider-settings a, a[href="#provider-settings"]');
		const providerPane = document.getElementById('provider-settings');
		const integrationTabLink = document.querySelector('a[href="#integration"]');
		const integrationPane = document.getElementById('integration');
		const mappingTabLink = document.querySelector('a[href="#carrier-mapping"]');
		const mappingPane = document.getElementById('carrier-mapping');

		function applyProviderVisibility() {
			const selected = providerSelect.value;
			panels.forEach(function (panel) {
				const inactive = panel.getAttribute('data-provider') !== selected;
				panel.classList.toggle('hidden', inactive);
			});
			const hasCarrier = Array.from(document.querySelectorAll('.shipments-carrier-mapping')).some(panel => panel.dataset.provider === selected);
			if (mappingTabLink) {
				mappingTabLink.classList.toggle('hidden', !hasCarrier);
				mappingTabLink.closest('li')?.classList.toggle('hidden', !hasCarrier);
			}
			if (!hasCarrier && mappingPane && !mappingPane.classList.contains('hidden')) {
				integrationTabLink?.click();
			}

			const hasProvider = !!selected;
			if (providerTabLink) {
				providerTabLink.classList.toggle('hidden', !hasProvider);
			}
			// If the Provider tab was active and we just cleared the provider, fall back to Integration.
			if (!hasProvider && providerPane && !providerPane.classList.contains('hidden')) {
				providerPane.classList.add('hidden');
				if (integrationPane) {
					integrationPane.classList.remove('hidden');
				}
				if (integrationTabLink) {
					integrationTabLink.classList.add('sel');
				}
				if (providerTabLink) {
					providerTabLink.classList.remove('sel');
				}
			}
		}

		providerSelect.addEventListener('change', applyProviderVisibility);
		applyProviderVisibility();
	}

	function initCarrierMappings() {
		document.querySelectorAll('.shipments-carrier-mapping').forEach(function (panel) {
			const sources = JSON.parse(panel.dataset.sources);
			const services = JSON.parse(panel.dataset.services);
			const rows = panel.querySelector('tbody');
			let nextIndex = 0;
			const label = key => Craft.t('shipments', 'settings.integrations.' + key);
			function addServiceOptions(input, options) {
				const entries = Object.entries(options);
				const counts = new Map();
				entries.forEach(([, name]) => counts.set(name, (counts.get(name) ?? 0) + 1));
				entries.forEach(([code, name]) => input.add(new Option(counts.get(name) > 1 ? name + ' (' + code + ')' : name, code)));
			}

			function addRow(mapping = {source: '', sourceService: '', service: ''}) {
				const row = document.createElement('tr');
				const prefix = panel.dataset.inputPrefix + '[carrierMappings][' + nextIndex++ + ']';
				function select(column, heading) {
					const cell = row.insertCell();
					const wrap = document.createElement('div');
					wrap.className = 'select fullwidth';
					const input = document.createElement('select');
					input.name = prefix + '[' + column + ']';
					input.setAttribute('aria-label', label(heading));
					wrap.append(input);
					cell.append(wrap);
					return input;
				}
				const source = select('source', 'shippingSource');
				const sourceService = select('sourceService', 'sourceService');
				const emptySourceService = document.createElement('input');
				emptySourceService.type = 'hidden';
				emptySourceService.name = sourceService.name;
				emptySourceService.value = '';
				sourceService.before(emptySourceService);
				const service = select('service', 'integrationService');
				source.required = true;
				service.required = true;
				source.add(new Option(label('chooseSource'), ''));
				const groups = new Map();
				sources.forEach(function (item) {
					if (!groups.has(item.group)) {
						const group = document.createElement('optgroup');
						group.label = item.group;
						groups.set(item.group, group);
						source.append(group);
					}
					groups.get(item.group).append(new Option(item.label, item.value));
				});
				function keepSavedOption(input, value) {
					if (value && !Array.from(input.options).some(option => option.value === value)) {
						input.add(new Option(label('unavailable') + ' (' + value + ')', value));
					}
					input.value = value;
				}
				keepSavedOption(source, mapping.source);
				function updateIntegrationServices(savedValue = '') {
					service.replaceChildren(new Option(label('chooseService'), ''));
					const options = Object.fromEntries(Object.entries(services).filter(([code]) => code !== 'auto' || source.value.startsWith('postie:')));
					addServiceOptions(service, options);
					keepSavedOption(service, savedValue);
				}

				function updateSourceServices(savedValue = '') {
					const selected = sources.find(item => item.value === source.value);
					const options = selected?.services ?? {};
					sourceService.replaceChildren();
					if (Object.keys(options).length) {
						addServiceOptions(sourceService, options);
						if (savedValue && !Object.hasOwn(options, savedValue)) {
							sourceService.add(new Option(label('chooseService'), ''), 0);
							sourceService.value = '';
						} else {
							sourceService.value = savedValue || '*';
						}
					} else {
						sourceService.add(new Option(label('noSourceService'), ''));
						keepSavedOption(sourceService, savedValue);
					}
					const noSourceService = sourceService.options.length === 1 && sourceService.options[0].value === '';
					sourceService.required = Object.keys(options).length > 0;
					sourceService.disabled = noSourceService;
					sourceService.parentElement.classList.toggle('disabled', noSourceService);
					emptySourceService.disabled = !noSourceService;
				}
				updateSourceServices(mapping.sourceService);
				updateIntegrationServices(mapping.service);
				source.addEventListener('change', () => {
					updateSourceServices();
					updateIntegrationServices(service.value === 'auto' && !source.value.startsWith('postie:') ? '' : service.value);
				});
				const remove = document.createElement('button');
				remove.type = 'button';
				remove.className = 'delete icon';
				remove.setAttribute('aria-label', label('removeMapping'));
				remove.addEventListener('click', () => { row.remove(); panel.dispatchEvent(new Event('change', {bubbles: true})); });
				row.insertCell().append(remove);
				rows.append(row);
				return source;
			}

			JSON.parse(panel.dataset.mappings).forEach(addRow);
			panel.querySelector('[data-add-mapping]').addEventListener('click', () => {
				addRow().focus();
				panel.dispatchEvent(new Event('change', {bubbles: true}));
			});
		});
	}
})(jQuery);

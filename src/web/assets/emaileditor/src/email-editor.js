import { Editor, Node } from '@tiptap/core';
import Link from '@tiptap/extension-link';
import StarterKit from '@tiptap/starter-kit';
import Document from '@tiptap/extension-document';
import Paragraph from '@tiptap/extension-paragraph';
import Text from '@tiptap/extension-text';
import './email-editor.css';

const TOKEN_PATTERN = /\{([a-zA-Z]+:[a-zA-Z0-9:_-]+)\}/g;

/**
 * A variable such as {order:reference}, shown as a pill and saved back as its token text.
 */
const Variable = Node.create({
	name: 'variable',
	group: 'inline',
	inline: true,
	atom: true,
	selectable: true,

	addOptions() {
		return { labels: {} };
	},

	addStorage() {
		return { touched: false };
	},

	onFocus() {
		this.storage.touched = true;
	},

	addAttributes() {
		return {
			token: {
				default: null,
				parseHTML: (element) => element.getAttribute('data-variable'),
				renderHTML: (attributes) => ({ 'data-variable': attributes.token }),
			},
		};
	},

	parseHTML() {
		return [{ tag: 'span[data-variable]' }];
	},

	renderHTML({ node }) {
		return ['span', { 'data-variable': node.attrs.token }, `{${node.attrs.token}}`];
	},

	renderText({ node }) {
		return `{${node.attrs.token}}`;
	},

	addNodeView() {
		return ({ node, editor, getPos }) => {
			const pill = document.createElement('span');
			pill.className = 'shipments-variable';
			pill.contentEditable = 'false';
			pill.textContent = this.options.labels[node.attrs.token] ?? node.attrs.token;

			const remove = document.createElement('button');
			remove.type = 'button';
			remove.className = 'shipments-variable-remove';
			remove.setAttribute('aria-label', Craft.t('shipments', 'emails.removeVariable'));
			remove.textContent = '×';
			remove.addEventListener('click', () => {
				const position = getPos();
				editor.chain().focus().deleteRange({ from: position, to: position + node.nodeSize }).run();
			});
			pill.append(remove);

			return { dom: pill };
		};
	},
});

/**
 * Turns {token} text into variable spans, leaving attributes such as a link's href as text.
 */
function tokensToSpans(html, labels) {
	// Parsed in a detached document, so markup in a saved body can't run its event handlers
	const container = new DOMParser().parseFromString(html, 'text/html').body;
	const walker = document.createTreeWalker(container, NodeFilter.SHOW_TEXT);
	const textNodes = [];
	while (walker.nextNode()) {
		textNodes.push(walker.currentNode);
	}

	for (const textNode of textNodes) {
		const text = textNode.nodeValue;
		// Known variables only, so a mistyped one stays visible as text
		const matches = [...text.matchAll(TOKEN_PATTERN)].filter((match) => match[1] in labels);
		if (matches.length === 0) {
			continue;
		}

		const fragment = document.createDocumentFragment();
		let lastIndex = 0;
		for (const match of matches) {
			fragment.append(text.slice(lastIndex, match.index));
			const span = document.createElement('span');
			span.setAttribute('data-variable', match[1]);
			fragment.append(span);
			lastIndex = match.index + match[0].length;
		}
		fragment.append(text.slice(lastIndex));
		textNode.replaceWith(fragment);
	}

	return container.innerHTML;
}

function spansToTokens(html) {
	const container = new DOMParser().parseFromString(html, 'text/html').body;
	for (const span of container.querySelectorAll('span[data-variable]')) {
		span.replaceWith(`{${span.getAttribute('data-variable')}}`);
	}

	return container.innerHTML;
}

function escapeHtml(text) {
	const container = document.createElement('div');
	container.textContent = text;
	return container.innerHTML;
}

/**
 * A grouped menu of variables, opened from a field's insert button.
 */
function createVariableMenu(button, tokenGroups, onPick) {
	const menu = document.createElement('div');
	menu.className = 'shipments-variable-menu hidden';
	menu.setAttribute('role', 'menu');

	for (const [groupLabel, tokens] of Object.entries(tokenGroups)) {
		const heading = document.createElement('div');
		heading.className = 'shipments-variable-menu-heading';
		heading.textContent = groupLabel;
		menu.append(heading);

		for (const [token, label] of Object.entries(tokens)) {
			const item = document.createElement('button');
			item.type = 'button';
			// One Tab stop for the menu; the arrow keys move between items
			item.tabIndex = -1;
			item.setAttribute('role', 'menuitem');
			item.className = 'shipments-variable-menu-item';
			item.textContent = label;
			item.addEventListener('click', () => {
				menu.classList.add('hidden');
				button.setAttribute('aria-expanded', 'false');
				onPick(token);
			});
			menu.append(item);
		}
	}

	const setOpen = (open) => {
		menu.classList.toggle('hidden', !open);
		button.setAttribute('aria-expanded', String(open));
	};
	button.setAttribute('aria-haspopup', 'menu');
	button.setAttribute('aria-expanded', 'false');

	button.addEventListener('click', () => {
		if (!menu.classList.contains('hidden')) {
			setOpen(false);
			return;
		}
		setOpen(true);

		// Under the button, moved left only as far as keeps it inside the field
		const container = menu.offsetParent;
		menu.style.top = `${button.offsetTop + button.offsetHeight + 4}px`;
		menu.style.left = `${Math.max(0, Math.min(button.offsetLeft, container.clientWidth - menu.offsetWidth))}px`;
		menu.querySelector('[role=menuitem]').focus();
	});
	menu.addEventListener('keydown', (event) => {
		const items = [...menu.querySelectorAll('[role=menuitem]')];
		const index = items.indexOf(document.activeElement);
		if (event.key === 'Escape') {
			setOpen(false);
			button.focus();
		} else if (event.key === 'Tab') {
			setOpen(false);
		} else if (event.key === 'Home' || event.key === 'End') {
			event.preventDefault();
			items.at(event.key === 'Home' ? 0 : -1).focus();
		} else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
			event.preventDefault();
			const step = event.key === 'ArrowDown' ? 1 : -1;
			items[(index + step + items.length) % items.length].focus();
		}
	});
	button.addEventListener('keydown', (event) => {
		if (event.key === 'Escape') {
			setOpen(false);
		}
	});
	document.addEventListener('click', (event) => {
		// Contains, since a click on the button's icon targets the icon
		if (!menu.contains(event.target) && !button.contains(event.target)) {
			setOpen(false);
		}
	});

	return menu;
}

/**
 * Inserts at the cursor, or at the end of a field the person hasn't clicked into yet.
 */
function insertVariable(editor, token) {
	editor.chain().focus(editor.view.hasFocus() || editor.storage.variable.touched ? null : 'end').insertContent({ type: 'variable', attrs: { token } }).run();
}

function createInsertButton() {
	const button = document.createElement('button');
	button.type = 'button';
	button.className = 'btn small shipments-variable-insert';
	// Drawn, since the font draws a typed + below center
	button.innerHTML = '<svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true"><path d="M6 1v10M1 6h10" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>';
	button.title = Craft.t('shipments', 'emails.insertVariable');
	button.setAttribute('aria-label', Craft.t('shipments', 'emails.insertVariable'));
	return button;
}

/**
 * A one-line field whose value is plain text, such as the subject or a recipient list.
 */
function initSingleLine(field, config) {
	const input = field.querySelector('input[type=hidden]');
	const mount = field.querySelector('.shipments-token-input');

	const editor = new Editor({
		element: mount,
		extensions: [
			Document.extend({ content: 'paragraph' }),
			Paragraph,
			Text,
			Variable.configure({ labels: config.labels }),
		],
		content: `<p>${tokensToSpans(escapeHtml(input.value), config.labels)}</p>`,
		editorProps: {
			attributes: { class: 'text fullwidth shipments-token-editor', 'aria-labelledby': `${input.id}-label` },
			// One line, since the value is a subject or address list
			handleKeyDown: (view, event) => event.key === 'Enter',
		},
		onUpdate: ({ editor: updated }) => {
			input.value = updated.getText();
		},
	});

	const button = createInsertButton();
	field.append(button, createVariableMenu(button, config.tokenGroups, (token) => {
		insertVariable(editor, token);
	}));
}

/**
 * The email body, a small rich text editor whose HTML keeps variables as {token} text.
 */
function initBody(field, config) {
	const input = field.querySelector('input[type=hidden]');
	const mount = field.querySelector('.shipments-token-input');
	const toolbar = field.querySelector('.shipments-body-toolbar');

	const editor = new Editor({
		element: mount,
		extensions: [
			StarterKit.configure({ heading: { levels: [2, 3] }, orderedList: false, codeBlock: false, code: false, blockquote: false, horizontalRule: false }),
			Link.configure({ openOnClick: false }),
			Variable.configure({ labels: config.labels }),
		],
		content: tokensToSpans(input.value, config.labels),
		editorProps: {
			attributes: { class: 'shipments-body-editor', 'aria-labelledby': `${input.id}-label` },
		},
		onUpdate: ({ editor: updated }) => {
			input.value = updated.isEmpty ? '' : spansToTokens(updated.getHTML());
		},
	});

	const commands = {
		bold: () => editor.chain().focus().toggleBold().run(),
		italic: () => editor.chain().focus().toggleItalic().run(),
		heading: () => editor.chain().focus().toggleHeading({ level: 2 }).run(),
		bulletList: () => editor.chain().focus().toggleBulletList().run(),
		link: () => {
			const href = window.prompt(Craft.t('shipments', 'emails.linkPrompt'), editor.getAttributes('link').href ?? '');
			if (href === null) {
				return;
			}
			if (href === '') {
				editor.chain().focus().unsetLink().run();
				return;
			}
			editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
		},
	};

	for (const control of toolbar.querySelectorAll('[data-command]')) {
		control.addEventListener('click', () => commands[control.dataset.command]());
	}

	const button = createInsertButton();
	toolbar.append(button, createVariableMenu(button, config.tokenGroups, (token) => {
		insertVariable(editor, token);
	}));
}

/**
 * Shows To only for a Custom recipient type, since a Customer email goes to the order's customer.
 */
function initRecipientToggle(form) {
	const recipientType = form.querySelector('select[name=recipientType]');
	const to = form.querySelector('#to-field');
	const toggle = () => to.classList.toggle('hidden', recipientType.value !== 'custom');
	recipientType.addEventListener('change', toggle);
	toggle();
}

/**
 * Hides the body while a template path is set, since the template controls the email's content.
 */
function initTemplateToggle(form) {
	const templatePath = form.querySelector('input[name=templatePath]');
	const body = form.querySelector('#body-field');
	const note = form.querySelector('#body-template-note');

	const toggle = () => {
		const hasTemplate = templatePath.value.trim() !== '';
		body.classList.toggle('hidden', hasTemplate);
		note.classList.toggle('hidden', !hasTemplate);
	};
	templatePath.addEventListener('input', toggle);
	templatePath.addEventListener('change', toggle);
	toggle();
}

function postForm(form, action) {
	const data = new FormData(form);
	data.set('action', action);
	return fetch(Craft.getActionUrl(action), {
		method: 'POST',
		body: data,
		headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
	}).then((response) => response.json().then((json) => ({ ok: response.ok, json })))
		// A response without JSON, such as a server error page
		.catch(() => ({ ok: false, json: { message: Craft.t('shipments', 'emails.requestFailed') } }));
}

/**
 * The Preview tab: renders the form's unsaved email for the chosen shipment, and sends a test.
 */
function initPreview(form) {
	const preview = form.querySelector('#shipments-email-preview');
	// Absent for someone who can't view shipments
	if (!preview) {
		return;
	}

	const frame = preview.querySelector('iframe');
	const fields = {
		to: preview.querySelector('[data-preview=to]'),
		subject: preview.querySelector('[data-preview=subject]'),
		from: preview.querySelector('[data-preview=from]'),
	};
	const error = preview.querySelector('[data-preview=error]');
	const notice = preview.querySelector('[data-preview=notice]');

	// Only the newest request's response shows, since an older one can arrive after it
	let latestRequest = 0;
	const refresh = () => {
		const request = ++latestRequest;
		return postForm(form, 'shipments/emails/preview').then(({ ok, json }) => {
			if (request !== latestRequest) {
				return;
			}
			show(ok, json);
		});
	};
	const show = (ok, json) => {
		error.classList.toggle('hidden', ok);
		error.textContent = ok ? '' : json.message ?? json.error ?? '';
		notice.classList.toggle('hidden', !json.notice);
		notice.textContent = json.notice ?? '';
		fields.to.textContent = json.to ?? '';
		fields.subject.textContent = json.subject ?? '';
		fields.from.textContent = json.from ?? '';
		frame.srcdoc = json.html ?? '';
	};

	preview.querySelector('[data-preview=refresh]').addEventListener('click', refresh);
	const testButton = preview.querySelector('[data-preview=test]');
	testButton.addEventListener('click', () => {
		// Disabled while sending, so a double click sends one test
		testButton.disabled = true;
		postForm(form, 'shipments/emails/send-test').finally(() => {
			testButton.disabled = false;
		}).then(({ ok, json }) => {
			if (ok) {
				Craft.cp.displaySuccess(json.message);
				if (json.notice) {
					Craft.cp.displayNotice(json.notice);
				}
			} else {
				Craft.cp.displayError(json.message ?? json.error);
			}
		});
	});

	// Refresh when the tab opens, so the preview shows the latest edits
	document.querySelector('a[href="#email-preview"]').addEventListener('click', refresh);
}

window.ShipmentsEmailEditor = {
	init(config) {
		const form = document.getElementById('main-form');
		for (const field of form.querySelectorAll('.shipments-token-field')) {
			if (field.dataset.multiline) {
				initBody(field, config);
			} else {
				initSingleLine(field, config);
			}
		}
		initRecipientToggle(form);
		initTemplateToggle(form);
		initPreview(form);
	},
};

# Emails

Send a notification email every time a shipment changes to a given status. The plugin ships no default emails; you build each one.

## Where to configure

**Shipments -> Settings -> Emails.** Admin-only by default (grant `shipments-manageEmails` to give others access). Someone with that permission and not `shipments-manageSettings` finds it at **Shipments -> Emails**.

Emails are saved in each environment's database, not in project config. An email edited on production stays there, and a deploy doesn't change it. Create emails on each environment that sends them.

The list shows each email's subject and recipients, with a dot for enabled or disabled. **Duplicate** copies an email and its triggers. The copy starts disabled.

Each email's page has these tabs:

1. **Content**: enabled toggle, name, recipient type, To (shown for a Custom recipient type), subject and body.
2. **Advanced**: CC, BCC, Reply-To and language.
3. **Templates**: an HTML template path that renders the whole email in place of the body, and a plain-text template path. Both autocomplete against your site templates.
4. **Triggers**: which status changes send this email, and which orders it sends for.
5. **Preview**: the email for a shipment, and a test send. A note shows when the shipment's order doesn't match **Match order**. Shown to people with View shipments.

Emails send from Craft's system email settings.

## Body and variables

Write the body in the editor, which has bold, italic, a heading, a bulleted list and links.

The **+** button beside a field adds a variable where the cursor is. It shows as a pill, and **×** removes it. Each prints a detail of the shipment, its order or the site when the email sends:

| Menu label        | Variable                    | Prints                                      |
|-------------------|-----------------------------|---------------------------------------------|
| **Order**         |                             |                                             |
| Order reference   | `{order:reference}`         | The order's reference                       |
| Order number      | `{order:number}`            | The order's 32-character number, for a link to an order page in your templates |
| Order date        | `{order:date}`              | The date the order was placed               |
| Order total       | `{order:total}`             | The order's total                           |
| Customer name     | `{order:customerName}`      | The name on the shipping address. Without a shipping address, the name on the billing address. |
| Customer email    | `{order:email}`             | The addresses a Customer email goes to      |
| Shipping method   | `{order:shippingMethod}`    | The shipping method                         |
| Shipping address  | `{order:shippingAddress}`   | The shipping address                        |
| Billing address   | `{order:billingAddress}`    | The billing address                         |
| **Shipment**      |                             |                                             |
| Shipment reference | `{shipment:reference}`     | The shipment's reference                    |
| Shipment status   | `{shipment:status}`         | The shipment's status                       |
| Shipped date      | `{shipment:shippedDate}`    | The date the shipment shipped               |
| Carrier           | `{shipment:carrier}`        | The carrier                                 |
| Shipping service  | `{shipment:service}`        | The shipping service                        |
| Tracking number   | `{shipment:trackingNumber}` | The tracking number                         |
| Tracking URL      | `{shipment:trackingUrl}`    | The tracking URL, for a link you add        |
| Tracking link     | `{shipment:trackingLink}`   | The tracking URL as a link                  |
| Tracking line     | `{shipment:tracking}`       | "Tracking number:" and the number, linked when the shipment has a tracking URL. Blank without a tracking number. |
| Items in the shipment | `{shipment:lineItems}`  | Each item in the shipment with its quantity. Its options print on the next line, except options whose name starts with `_`. |
| **Site**          |                             |                                             |
| Site name         | `{site:name}`               | The site's name                             |
| Site URL          | `{site:url}`                | The site's URL                              |
| **Order fields**  |                             |                                             |
| The field's name  | `{order:field:handle}`      | A field from the order's field layout. A field without a text value, such as a relation, prints blank. |

The subject, To, CC, BCC and Reply-To take the same variables. Admins can also use Twig in these fields, and environment variables in To, CC, BCC and Reply-To. Only admins can add or change Twig or environment variables, because both can read Craft's configuration and secrets. Other people can save the email when those parts are unchanged.

Saving requires a body or an HTML template path.

When a variable prints blank on a line, paragraph, heading or bullet of its own, the sent email leaves out that line. Blank lines you type stay.

Without an HTML template path, the body renders inside Craft's HTML email template (**Settings -> Email**), as Craft's own messages do, or Craft's default email layout when that setting is blank. Unless you set a plain-text template path, the body's text is the plain-text part. With an HTML template path, the template renders the whole email and the body editor is hidden. See the [email templates dev guide](../dev-guide/email-templates.md).

## Recipients

- **Customer**, sends to the order's customer email, or to the recipients an [`EVENT_DEFINE_CUSTOMER_RECIPIENTS`](../reference/events.md#emailsevent_define_customer_recipients) handler sets. Renders in the order's language (or the site default).
- **Custom**, sends to whatever addresses you put in **To**. An admin can use Twig in the field for dynamic addressing:
  ```twig
  {% if shipment.carrier == 'UPS' %}ups-ops@your-store.example{% else %}fedex-ops@your-store.example{% endif %}
  ```
  Separate multiple addresses with commas, semicolons, or whitespace.

## Templates

Templates render with `shipment` and `order` available, plus the to/from codes, the user who made the change, and any note the admin left. Authoring or customizing templates is developer work; see the [email templates dev guide](../dev-guide/email-templates.md) for the full variable list and a starter template.

## Transition triggers

This controls "when does this send." The email's **Triggers** tab has a checkbox per status. Check one or more. The email sends when a shipment changes into *any* checked status.

Uncheck and save to remove a trigger. Multiple emails can share a trigger. A status change queues each one whose **Match order** rules match the order.

**You have to save the email before you can check triggers.** The UI shows a "Save the email first" note when you're creating a new email.

## Match order

**Match order**, on the **Triggers** tab, limits the email to orders that match its rules. It uses Commerce's order condition builder, with rules such as shipping method, order total and customer. An email without rules sends for every order.

To send different emails for the same status, give each email the same trigger and its own rules. For example, a "Your order has shipped" email whose shipping method is not one of **Local Pickup**, and a "You picked up your order" email whose shipping method is one of **Local Pickup**.

## How the send works

1. An admin (or webhook, or API) changes a shipment's status.
2. The plugin writes the new status and a history row in a single save.
3. For every enabled email with a trigger for the new status and **Match order** rules that match the order, the plugin queues a send job.
4. The queue push happens in the same save, so an email can't queue if the status change rolls back. No orphan emails, no lost sends.
5. The queued job runs in the background, renders the email, and sends through Craft's mailer.

## Disabled emails

Flipping Enabled off stops all future sends. Jobs already in the queue still run. It's all-or-nothing per email. To keep one version live and another paused, use **Duplicate**.

## Language

The email renders in the order's language by default, or in a specific site language if you set the email's `language` field. The plugin switches the active language before rendering, the same way Commerce does for its own emails.

## Common patterns

**Customer-facing milestone:**

- "Your order has shipped", bound to `shipped`.

**Internal alerts:**

- "Shipment on hold", custom recipient `warehouse-lead@your-store.example`, bound to `on_hold`.
- "Shipment canceled", custom recipient `cs@your-store.example`, bound to `cancelled`.

**A "please ship this" email for 3PLs:**

- Custom recipient for the 3PL dispatch inbox, bound to `in_progress`.

## Testing

On the **Preview** tab, choose a shipment. The tab starts with the newest shipment. It shows the email's From, To and Subject above the email:

- **Refresh** shows the page's latest changes.
- **Send a test** sends it to you, not to the shipment's customer.

Both use the page's unsaved changes.

## What breaks if...

- **You delete an email.** All its transition bindings delete with it. Future matching changes no longer fire it. History and already-sent emails are unaffected.
- **You delete or rename the template an email's HTML template path names.** The next send fails, logs the error, and the queue marks the job failed per its retry policy. Fix the path; jobs don't retry on their own after the queue gave up, so requeue them.
- **A recipient renders to an address that isn't valid.** The send fails and logs the error. The email doesn't go to its other recipients either.

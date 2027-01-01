# fileMagician roadmap

For the next architecture work, start with [File Manager and companion applications](#file-manager-and-companion-applications). The [application boundaries](ARCHITECTURE.md#application-boundaries) define ownership and the [performance budgets](ARCHITECTURE.md#performance-budgets) define the release targets.

## Forms, email and subscribers

Phase 1 follows milestones P0–P5 in this section.

**Goal** — A site owner can design a form, test its emails locally, deploy it on shared PHP hosting and manage the conversation from fileMagician. A visitor can confirm a subscription and unsubscribe. A failed email must never cost the owner a submission.

Page Builder owns form design and actions. The **Mail** workspace owns connections, delivery history, submissions, subscribers and connected mailboxes. The **Email Designer** and **Mail Catcher** should open independently and from the form being edited. Reuse the existing title bar, sidebars, theme, accessible icon controls and footer across these tools.

### Start here when resuming work

Read the [product brainstorm](#product-brainstorm) for intent, including the [security checklist](#9-security-and-trust) and [architecture diagram](#10-how-everything-connects). See the [implementation notes](#implementation-notes) for design constraints and the [tracker](#tracking-and-priorities) for progress. **Done** means the row’s criteria have been verified. **In progress** rows describe what works and what remains to check. The diagrams below describe the intended system. The phases are a suggested build order. The handoff lists the remaining deployment checks.

The primary user is a freelancer or small business owner who builds locally and deploys a ZIP to ordinary PHP hosting. They may have no shell, Git, cron, database or paid email service. They need to see a customer's enquiry even if their SMTP password expired yesterday. A developer needs to test the same workflow without emailing real customers.

| Design decision | Why it matters |
| --- | --- |
| Preserve standalone form capture | A website should keep accepting enquiries without a running fileMagician session, a mail connection or a third-party form endpoint. Keep static and external-URL exports available. |
| Keep sending optional and explicit | A site owner can start with the inbox alone, then enable notifications, replies or verification separately. Importing a draft or deploying a ZIP must never silently enable real sending. |
| Configure mail from the builder and reuse it elsewhere | A user editing a form should be able to create a connection, design a reply and test it without losing the selected block. Central settings prevent each form from keeping its own password. |
| Separate local testing from production | A local copy of a live site must be safe to exercise with realistic data. Capture, disabled and live modes must be visible before a user presses Send. |
| Build transactional email first | A single enquiry exercises capture, templates, routing, delivery and recovery. Full mailbox synchronization and bulk campaigns add separate operational responsibilities and can ship later. |
| Keep hosting claims precise | Project permissions govern fileMagician actions. Executable PHP runs with the hosting account's permissions. Explain that boundary wherever users configure deployment or private mail storage. |

## Product brainstorm

The ten sections below preserve the original proposal, examples and diagrams. Use the [implementation tracker](#tracking-and-priorities) for current status. Record later decisions under [implementation notes](#implementation-notes) so they remain distinguishable from the proposal.

The proposal adds a **Mail workspace** alongside Editor, Database, Image Editor and Page Builder. A freelancer should be able to build a client site, design the forms and emails, test them locally, deploy to shared hosting and manage enquiries from the same application.

### 1. Email delivery settings

Centralize delivery settings across fileMagician applications. Let owners save multiple connections, select a default per project and configure a connection directly from Page Builder.

| Delivery method | Use case |
| --- | --- |
| PHP `mail()` | Basic shared hosting |
| Custom SMTP | Existing business email accounts |
| Brevo | Transactional and marketing emails |
| Postmark | Transactional emails |
| Amazon SES | High-volume delivery |
| Resend | Developer-focused delivery |
| SendGrid | Transactional and marketing emails |
| Local mail catcher | Development and testing |
| Disabled | Prevent outgoing emails |

**Connection settings**

- Sender name, email and reply-to address
- Host, port, authentication and encryption
- Provider-specific configuration
- Daily sending limits
- Retry policy and timeout
- Send test email
- Connection diagnostics
- Delivery history and failure reasons
- Optional fallback provider

Credentials should remain in private server-side storage and be excluded from builder JSON, browser storage and exported website archives.

### 2. Advanced form actions

Every form should support multiple submission actions, configurable through Page Builder. A contact form could automatically perform the following steps.

1. Validate the submission.
2. Save it to the inbox.
3. Notify the business owner.
4. Send a personalized acknowledgement.
5. Assign the submission to a department.
6. Redirect the visitor to a thank-you page.

#### Conditional actions

Users should be able to build rules visually.

```text
WHEN
  Department equals Sales

THEN
  Send notification to sales@example.com
  Send Sales acknowledgement template
  Add tag "Sales lead"

OTHERWISE
  Send notification to support@example.com
```

Other useful actions include webhooks, downloadable confirmations, lead categorization and appointment acknowledgements.

### 3. Dedicated email template designer

Provide a standalone tool that can also open directly from Page Builder. Reuse the builder's editing experience and supply components designed for email clients.

```text
┌──────────────────────────────────────────────────────────┐
│ Templates   Desktop  Mobile   Preview   Test   Save      │
├────────────┬──────────────────────────────┬───────────────┤
│ Components │                              │ Properties    │
│            │        Brand logo            │               │
│ Header     │                              │ Background    │
│ Text       │    Hello {{name}},           │ Typography    │
│ Image      │                              │ Spacing       │
│ Button     │    Thanks for contacting us. │ Alignment     │
│ Columns    │                              │               │
│ Divider    │       [View request]         │ Dynamic data  │
│ Social     │                              │               │
│ Footer     │        Social icons          │               │
├────────────┴──────────────────────────────┴───────────────┤
│ HTML  •  Plain text  •  Sample data  •  Delivery checks │
└──────────────────────────────────────────────────────────┘
```

#### Dynamic placeholders

Provide an insertable placeholder picker with autocomplete. Custom form fields should automatically become available as placeholders.

| Placeholder | Value |
| --- | --- |
| `{{name}}` | Visitor's name |
| `{{email}}` | Submitted email |
| `{{message}}` | Submitted message |
| `{{form.name}}` | Form name |
| `{{submission.id}}` | Reference number |
| `{{submission.date}}` | Submission date |
| `{{site.name}}` | Website name |
| `{{site.logo}}` | Brand logo |
| `{{verification_url}}` | Newsletter verification link |
| `{{unsubscribe_url}}` | Unsubscribe link |

#### Designer capabilities

- Drag-and-drop email components
- Responsive, email-compatible HTML
- Inline CSS generation
- Visual and HTML editing
- Automatic plain-text version
- Shared headers, footers and brand settings
- Conditional content
- Placeholder fallback values
- Preview with sample or real submission data
- Test email and local capture
- Version history
- HTML and `.eml` export
- Checks for missing placeholders, images and links

Include professionally designed starter templates for verification, welcome messages, contact acknowledgements, quotations, invoices, password resets, newsletters and order confirmations.

### 4. Newsletter management

Support lightweight subscriber management for standalone newsletter forms and shared footer signups.

#### Double opt-in workflow

```text
Visitor subscribes
        ↓
Pending subscriber
        ↓
Verification email
        ↓
Visitor confirms address
        ↓
Active subscriber
        ↓
Welcome email
```

- Single or double opt-in
- Configurable verification expiry
- Resend verification
- Duplicate detection
- Subscriber lists and tags
- Consent history
- Custom confirmation pages
- Unsubscribe links
- Suppression lists
- Bounce and complaint tracking where supported
- CSV import and export

Subscriber statuses include **Pending, Active, Unsubscribed, Bounced, Complained and Blocked**.

### 5. Unified inbox and submission management

Expand the current Form inbox into a communication workspace with private SQLite storage.

```text
┌──────────────┬──────────────────────┬─────────────────────┐
│ Inbox     12 │ John Smith           │ Website enquiry     │
│ Starred      │ Website enquiry      │                     │
│ Forms      8 │                      │ Hello, I would like │
│ Subscribers  │ Sarah Williams       │ a quotation for...  │
│ Sent         │ Pricing request      │                     │
│ Drafts       │                      │ Submitted fields    │
│ Scheduled    │ David Brown          │ Delivery history    │
│ Failed     2 │ Newsletter signup    │                     │
│ Spam         │                      │ Reply  Forward      │
│ Trash        │                      │ Archive  Delete     │
└──────────────┴──────────────────────┴─────────────────────┘
```

- Search and advanced filters
- Conversation threads
- Reply, forward and compose
- Internal notes
- Labels, priorities and statuses
- Bulk actions
- Saved replies
- Attachments
- Submission metadata
- Email delivery timeline
- Export and retention policies

Link a form submission, its acknowledgement, outgoing replies and incoming responses into one conversation.

### 6. Local mail catcher

Provide a built-in Mailpit-style experience. When developing locally, capture emails so developers can inspect them without sending to real recipients.

| Feature | Purpose |
| --- | --- |
| HTML preview | Inspect rendered email |
| Mobile preview | Check responsive layout |
| Plain text | Inspect alternative content |
| Raw source | Debug MIME and headers |
| Attachments | Inspect generated documents |
| Link inspection | Test verification and reset links |
| Spam checks | Identify common delivery issues |
| Resend | Deliver a captured email deliberately |
| Failure simulation | Test application error handling |
| SMTP listener | Capture messages from other local applications |

The catcher should have two modes.

- **Embedded capture** for emails generated by fileMagician and its exported forms. This can work entirely through PHP.
- **Local SMTP server** for Laravel, WordPress, Node.js and other applications configured to send through it. This requires a running local service.

### 7. Real email inbox on hosted servers

Provide an email client inside fileMagician. Users could connect accounts such as `support@example.com`, `sales@example.com` and `hello@example.com`.

| Connection | Purpose |
| --- | --- |
| IMAP | Read and synchronize an existing mailbox |
| SMTP | Send and reply to emails |
| Provider APIs | Integrate supported email services |
| Inbound webhooks | Receive messages through supporting providers |
| Local capture | Inspect development emails |

#### Features

- Multiple mailboxes
- Unified inbox
- Folder management
- Conversation view
- Rich-text composer
- Signatures
- Reply and forward
- Attachment management
- Scheduled sending
- Email templates
- Automatic filtering and tagging

**Hosting boundary** — Receiving arbitrary email addresses requires an existing mailbox, configured catch-all address, or inbound email provider. Installing fileMagician alone cannot make a shared hosting account receive email for a domain. Building a public mail server is outside scope.

### 8. SQLite storage and delivery queue

A private SQLite database per site stores the following records.

- Mail accounts
- Templates and revisions
- Form submissions
- Subscribers and consent records
- Conversations
- Outgoing messages
- Delivery attempts
- Scheduled messages
- Suppression lists

The delivery queue allows failed messages to be retried without losing the original form submission.

| Environment | Processing |
| --- | --- |
| Local development | Embedded catcher or local worker |
| Basic shared hosting | Immediate delivery and request-triggered retries |
| Shared hosting with cron | Scheduled queue processing |
| VPS or dedicated server | Continuous background worker |

Without cron or a worker, scheduled delivery cannot be guaranteed at an exact time. The UI should make that clear.

### 9. Security and trust

Email introduces additional responsibilities. I would build these safeguards into the design from the beginning.

- Private credential storage
- Masked secrets and credential rotation
- Sender identity verification
- Protection against email header injection
- Safe placeholder rendering
- Sanitized incoming email previews
- Remote email images blocked by default
- Submission and sending rate limits
- Restricted automatic reply recipients
- Expiring, single-use verification links
- Protection against automated reply loops
- Configurable data retention
- Separate development and production configurations
- Explicit confirmation before sending bulk emails

A prominent **Capture mode** indicator would help developers avoid accidentally sending test messages to real customers.

### 10. How everything connects

```text
                  Page Builder
                       │
                  Form Designer
                       │
               Submission Engine
                  ┌────┴────┐
                  │         │
              Form Inbox   Rules
                  │         │
               SQLite       ├── Notifications
                  │         ├── Auto replies
                  │         └── Verification
                  │                  │
                  │          Email Templates
                  │                  │
                  └────────── Delivery Queue
                                     │
                     ┌───────────────┼──────────────┐
                     │               │              │
                 PHP Mail          SMTP        Provider API
                     │               │              │
                     └───────────────┼──────────────┘
                                     │
                            Delivery History
```

### Recommended tools and priorities

| Tool | Responsibility |
| --- | --- |
| **Form Designer** | Collect information and configure workflows |
| **Email Designer** | Create reusable personalized emails |
| **Mail** | Manage conversations, submissions and subscribers |
| **Mail Catcher** | Test and debug email locally |

Prioritize transactional email, form workflows, template design and local testing before expanding into a full email client or newsletter campaign platform. Those capabilities directly complement the existing builder and remain useful on inexpensive shared hosting.

## Implementation notes

The diagram in section 10 shows the original product concept. Its branches describe responsibilities. Save the submission in SQLite before dispatching mail and route local captures away from live transports. Incoming replies enter through a connected mailbox or webhook and join the conversation in Mail.

| Brainstorm section | Tracker coverage |
| --- | --- |
| [1. Email delivery settings](#1-email-delivery-settings) | M01–M06, E01 |
| [2. Advanced form actions](#2-advanced-form-actions) | A01–A05, E03 |
| [3. Dedicated email template designer](#3-dedicated-email-template-designer) | T01–T05 |
| [4. Newsletter management](#4-newsletter-management) | N01–N05, E01 |
| [5. Unified inbox and submission management](#5-unified-inbox-and-submission-management) | F04–F05, S01–S05, I01–I02 |
| [6. Local mail catcher](#6-local-mail-catcher) | C01–C03, E02 |
| [7. Real email inbox on hosted servers](#7-real-email-inbox-on-hosted-servers) | I01–I04, E04 |
| [8. SQLite storage and delivery queue](#8-sqlite-storage-and-delivery-queue) | S01–S05, E04 |
| [9. Security and trust](#9-security-and-trust) | All phases. Apply the security checklist and release checks to each affected feature. |
| [10. How everything connects](#10-how-everything-connects) | End-to-end verification across forms, storage, rules, templates, queue, transports and history. |

### Submission and deployment examples

**Example journey** — A visitor selects Sales on the contact form. The receiver saves the enquiry and gives it a reference. A rule tags it as a sales lead, notifies the configured sales address and sends the visitor a personalized acknowledgement. The owner sees both outcomes beside the submission. If only the acknowledgement fails, retry that action alone. Once a mailbox is connected, the visitor's reply joins the same conversation.

**Newsletter journey** — A shared footer and a standalone signup can feed the same list. Record a pending signup, send the verification template, let the visitor confirm on a dedicated page, activate membership once and send one welcome email. Unsubscribe and suppression checks apply even to already queued campaigns. Existing signup CSVs contain addresses without verification evidence.

**Deployment boundary** — The ZIP carries form definitions, selected actions, required template content and connection references. Resolve secrets privately on the destination host. If a reference is missing, retain the submission, show the owner which connection needs setup and keep the affected action from sending. An external URL continues to hand processing to that service. fileMagician cannot claim receipt or delivery for that path without a separate integration.

### Submission storage and delivery recovery

The PHP receiver and Form inbox share private, per-deployment storage keyed by the absolute deployment path. Mail and forms require PDO SQLite. Keep draft deletion separate from submission deletion and support portable inbox backups for site moves.

| Records | What must remain linked |
| --- | --- |
| Site and mail accounts | Deployment, environment, connection reference, sender identity and defaults. Keep credentials in private host configuration. |
| Forms and submissions | Form and page identity, submitted answers, receipt time, tags, read state and the reference shown to the visitor. |
| Templates and revisions | Subject, HTML, plain text, placeholders and the version used for a queued message. Editing a template should not silently rewrite pending mail. |
| Jobs and delivery attempts | Submission, action, recipient, connection, attempt times, outcome, provider reference, redacted error and next retry. |
| Subscribers and consent | List membership, consent wording and source, confirmation, unsubscribe history and suppression reasons. |
| Conversations and messages | Original submission, acknowledgements, inbound replies, sent messages, attachments and internal notes. |

Save the enquiry before contacting any provider. Recover interrupted work without creating a second job for the same submission and action. If the provider may have accepted a message before the connection failed, flag it for review. Blind retries can send duplicates. Keep **captured**, **accepted**, **delivered** and **bounced** distinct in the UI.

| Environment | How work runs | What the user can expect |
| --- | --- | --- |
| Local development | Embedded capture by default, optional local worker or SMTP listener | Inspect and replay test messages without external delivery. |
| Basic shared hosting | Attempt immediately after saving, retry on later requests or by manual action | Idle sites may have overdue jobs. Show the last run, queue age and a manual processing control. |
| Shared hosting with cron | Run due jobs at configured intervals | Show the interval and last successful run. Timing depends on the host's scheduler. |
| VPS or dedicated server | Optional continuous worker | Show worker health and recover interrupted jobs after restart. |

### Phase 1 deployment decisions

- Use a fresh site database without migrating legacy files. Support portable inbox backups for site moves.
- Resolve a named connection through the deployed site's owner-only settings. A site can explicitly inherit named connections and environment defaults from its project root. The exported PHP receiver locates settings with the existing absolute-path key. An editor on another subdomain can specify the public site's document root through private host configuration.
- Bundle PHPMailer for TLS SMTP and MIME. Treat transport acceptance as a handoff. A claim that expires in flight requires operator review. Keep capture jobs out of live transports and require explicit live replay. Intake previews use a durable intent tied to the stored submission.
- The Phase 1 Mail Catcher can inspect links and captured attachments. Opening a subscription link shows a confirmation prompt. [Deployment and operation](DEPLOY.md#configure-mail-for-an-exported-site)
- Page Builder copies selected email templates into the exported receiver. The destination host controls live actions and private endpoints. Editing the source template requires selecting it again and re-exporting the site.
- Use the deployed connection’s From address and a validated visitor email for Reply-To. Consent wording, source, time and opt-in policy belong to each list signup. Historical email addresses alone confer no consent. On signup, retain the latest 24 history events. Configured signups default to double opt-in. Imports stay pending. Private subscriber state is separate from historical signup records. Campaigns require a recent scheduler run and an explicit recipient review.
- Trash cleanup is opt-in and separate from mail history and subscriber suppression. Mailbox access uses password-authenticated IMAPS. Manual refresh reads recent headers. Scheduled INBOX sync requires opt-in per account and live cron or worker execution. IMAPS and optional Postmark inbound webhooks link replies only with exact reply references and matching sender addresses. Delivery callbacks for Brevo and Postmark use separate HTTP Basic credentials over HTTPS. See [deployment and provider setup](DEPLOY.md#conversations-and-connected-mailboxes).

### Mail settings, templates and local testing

The intended workflow is **choose a connection → compose with form data → capture a sample → explicitly test delivery → enable the action**. The builder should show the same saved connections and templates as Mail. Keep the basic setup short and put TLS details, rate limits, retries and fallback under advanced settings.

| User task | Expected experience |
| --- | --- |
| Choose a sender | Offer Disabled, Capture, host PHP `mail()`, custom SMTP and provider presets. A preset fills connection settings. Provider APIs and delivery callbacks are separate capabilities. |
| Diagnose a connection | Distinguish configuration errors, failed authentication, transport acceptance and evidence of delivery. A test to an explicitly chosen address should show the stage reached. |
| Design an email | Use a component palette, central canvas and properties sidebar. Switch between desktop, mobile, HTML and plain text. Reuse brand elements and generate email-compatible markup with inline CSS. |
| Insert dynamic values | Offer fields from the selected form, submission and site through a picker. Preview `Hello {{name}}` with sample data, supply a fallback for a missing name and warn when a field is renamed. Offer verification and unsubscribe links only in applicable templates. |
| Test locally | Inspect rendered mail, headers, source, attachments and links. Check for missing content and common spam indicators. Simulate failures. The optional local SMTP listener can capture mail from Laravel, WordPress or Node.js. |

### Mailbox integration details

The existing **Form inbox** reads submissions from a deployed site. A **Mail Catcher** records test messages. A **connected mailbox** receives real correspondence for an address the user controls. These sources can share a conversation view, but connecting SMTP alone does not enable incoming mail.

| Capability | Intended behavior |
| --- | --- |
| Account setup | Connect existing support, sales or personal accounts. Use IMAP for mailbox access and SMTP for sending, or supported provider APIs. Explain required host extensions and outbound connectivity before setup. |
| Inbox layout | Show accounts and folders on the left, a searchable message list in the center and a reading or reply pane on the right. Offer unified and per-account views with unread counts. |
| Folders and organization | Include Inbox, Starred, Forms, Subscribers, Sent, Drafts, Scheduled, Failed, Spam, Archive and Trash. Support filters, automatic labels, priorities, assignment, internal notes and bulk actions. |
| Compose and reply | Choose a sending identity, use signatures and saved replies, attach files, save drafts and follow the sent message in the conversation. Keep internal notes out of outgoing mail. |
| Synchronization | Support manual refresh on basic hosting, scheduled sync where available and reconnection without duplicating messages. Show stale data and the last successful sync. |
| Inbound routing | Match replies to the right site and conversation using message references. Leave ambiguous messages unlinked for review. Forwarding, catch-all addresses and inbound webhooks require configuration with the domain or mail provider. |

Operating a public mail server is outside scope. A site owner should still have a useful submission inbox when their host provides no mailbox access.

### Security requirements for implementation

Treat public visitors, incoming messages and imported drafts as untrusted inputs. The site owner controls sender identities, notification destinations and whether an action can deliver real mail. Apply these boundaries as each feature ships.

| Risk | Product decision |
| --- | --- |
| Accidental live delivery | Show the environment, mode and sender before tests. Require explicit confirmation for live replay and bulk sends. Capture and Disabled must never fall back to a live connection. |
| Credential exposure | Keep credentials outside the web root and out of templates, browser storage, logs, drafts and exports. Mask saved values, support rotation and avoid returning stored secrets to the browser. |
| Spam and impersonation | Verify sender identities where supported. Use the configured sender and validated Reply-To. Restrict auto-replies to approved fields and templates, reject header injection, apply rate limits and prevent reply loops. |
| Unsafe content | Escape placeholders according to context. Sanitize and isolate incoming HTML, block remote images by default, handle attachments defensively and keep internal notes private. |
| Unauthorized access | Scope reads and changes to the signed-in workspace and deployed site. Enforce read-only mode and CSRF protection. Public handlers must never expose inbox data or administrative actions. |
| Consent and privacy | Use expiring, single-use verification tokens, require deliberate confirmation and respect suppression before dispatch. Define retention, deletion and backup behavior for submissions, mail, consent history and logs. |

## Tracking and priorities

Use **Planned**, **In progress**, **Blocked** or **Done** in the status column. Keep IDs stable when reordering work. When starting a row, link its issue or PR in the status cell. For blocked work, record what would unblock it. Mark a row **Done** after verifying its completion criteria and updating the relevant usage or deployment documentation.

| Phase | Outcome | Depends on |
| --- | --- | --- |
| P0 | Preserve working form capture and existing sites | Current release |
| P1 | Configure delivery, store submissions reliably and test without sending real mail | P0 |
| P2 | Design branded emails and automate form notifications and replies | P1 |
| P3 | Verify newsletter subscriptions and manage consent | P1–P2 |
| P4 | Organize conversations and connect real mailboxes | P1–P2 |
| P5 | Extend provider support, automation and developer tools | Relevant earlier features |

**First release target** — P1 and P2 together. A contact form should work end to end before we expand into mailbox synchronization or bulk campaigns. P3 and P4 can proceed independently once their dependencies are ready.

### Phase 1 verification

All 42 Phase 1 rows have local implementation coverage. The [hosted release checks](#hosted-release-checks) remain open. The local transport tests use temporary certificates and loopback services. They do not deliver mail to a customer, contact a provider account or establish production deliverability.

| Evidence | What it verifies |
| --- | --- |
| [Form delivery tests](tests/Unit/FormDeliveryTest.php) | Rendering, versions, routing, consent, suppression, retention, event authentication, duplicate handling and campaign controls. |
| [Transport integration tests](tests/Feature/MailTransportTest.php) | TLS SMTP authentication and rejection, PHP mail with a local sink, fallback, limits, explicit replay, HTTPS checks and retries, provider API fixtures, scheduled messages, campaigns, IMAP folders, read state, stale IDs and interrupted refresh recovery. |
| [Packaged-site browser tests](tests/Browser/PageBuilderTest.php) | ZIP export, local capture, subscription and reset links, manual processing, cron, worker retries, account setup and responsive layouts. |

The [deployment guide](DEPLOY.md#design-email-and-configure-form-actions) covers setup, privacy and operating limits. To repeat the transport checks, install the development dependencies, enable PHP cURL with IMAPS and OpenSSL, and run `vendor/php/bin/phpunit tests/Feature/MailTransportTest.php`. The suite needs the OpenSSL CLI, Node.js, local loopback sockets and a Unix PHP environment with `/bin/cat` as the isolated mail sink.

#### Provider API evaluation

Brevo and Postmark are the initial transactional API integrations. Keep the existing SMTP presets for the following providers. Their event formats and authentication require separate integration work before enabling their APIs.

| Provider | Decision |
| --- | --- |
| Amazon SES | Keep SMTP for now. An API integration would need regional configuration, [event destinations](https://docs.aws.amazon.com/ses/latest/dg/event-publishing-add-event-destination-sns.html) and [SNS signature verification](https://docs.aws.amazon.com/sns/latest/dg/sns-verify-signature-of-message.html). |
| SendGrid | Keep SMTP. A future adapter must verify [signed webhook requests](https://www.twilio.com/docs/sendgrid/for-developers/tracking-events/getting-started-event-webhook-security-features) and deduplicate each event in a batch. |
| Resend | Evaluate first if another API is needed. Its [signed webhook workflow](https://resend.com/docs/webhooks/verify-webhooks-requests) needs the raw body, Svix headers, timestamp validation and event deduplication. |

### P0 · Existing Page Builder features

See [Page Builder forms on shared hosting](README.md#page-builder-forms-on-shared-hosting) for the current deployment workflow and storage limits.

| ID | Feature | Behavior to preserve | Status |
| --- | --- | --- | --- |
| F01 | Form designer | Drag, click or reorder 12 field types. Configure labels, widths, choices, required fields, limits and conditional visibility. | Done |
| F02 | Submission routing | Contact forms, newsletter blocks and shared footer signups support external URLs or an exported PHP receiver. Preview never submits. | Done |
| F03 | Hosted capture | The standalone receiver validates fields, applies spam and rate checks and saves submissions in SQLite outside the web root. | Done |
| F04 | Form inbox | Open a deployed folder in the current workspace, view submissions, filter unread entries, mark read or unread and delete with confirmation. Respect read-only projects. | Done |
| F05 | Signup export | Download unique newsletter addresses as CSV, excluding contact submissions. Existing records contain no proof of email ownership. | Done |

### P1 · Storage and delivery reliability

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| S01 | SQLite storage | The manager, worker and exported receiver share one private database per deployment for submissions, settings, templates, audiences and delivery data. | Done |
| S02 | Backup and recovery | Preserve IDs and read state, verify totals, restore backups without duplicates, and document moving a site to a different path. | Done |
| S03 | Outgoing queue | Save the submission before delivery. Track each action separately, prevent duplicate dispatch on retries, recover interrupted jobs and flag uncertain outcomes for review. | Done |
| S04 | Shared hosting execution | Support immediate sending, request-triggered retries, manual processing, optional cron and a background worker. Show the active method and last run. Explain timing limits when no scheduler is available. | Done · [Local verification](#phase-1-verification) |
| S05 | Delivery history | Show queued, attempted, accepted, failed and retry states per submission. Show delivery or bounce only with supporting evidence. Allow controlled retries and cancellation of queued jobs. | Done |

### P1 · Mail settings and transport

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| M01 | Central connection manager | Configure named connections in Mail settings or directly from Page Builder. Select defaults per project, site and environment, with per-action overrides. | Done |
| M02 | Delivery methods | Offer Disabled, Capture, PHP `mail()` and authenticated SMTP. Configure sender name, From, Reply-To, host, port, TLS, authentication and timeout. Explain unavailable host features. | Done · [Local verification](#phase-1-verification) |
| M03 | Provider presets | Provide editable SMTP presets for Brevo, Postmark, Amazon SES, SendGrid and Resend. Keep custom SMTP available. Track provider-specific API support separately. | Done |
| M04 | Deployment setup | Export connection references only. Let the owner bind them to private credentials on the destination host without shell access. Missing connections keep submissions available and surface a setup warning. | Done |
| M05 | Test email and diagnostics | Check configuration and connection, then send to an explicitly chosen test address. Show capture, transport acceptance or failure, with actionable errors and redacted logs. | Done · [Local verification](#phase-1-verification) |
| M06 | Sending controls | Configure daily limits, timeouts, retry intervals and maximum attempts. Allow explicit fallback only for confirmed failures. Never route disabled or captured mail to a live provider. | Done · [Local verification](#phase-1-verification) |

### P1 · Local mail catcher

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| C01 | Embedded capture | Default local testing to capture. Show a persistent mode indicator. Generated forms and test emails appear locally with no outbound delivery. | Done |
| C02 | Message inspection | Inspect desktop and mobile HTML, plain text, headers, recipients, raw MIME, links and attachments. Check for common spam indicators. Download an EML file and clear test messages. | Done |
| C03 | Workflow testing | Exercise verification and reset links locally, simulate temporary and permanent delivery failures, and require explicit confirmation before resending a captured message through a live connection. | Done · [Local verification](#phase-1-verification) |

### P2 · Email template designer

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| T01 | Visual editor | Drag and reorder headers, logos, text, images, buttons, columns, dividers, social links and footers. Share brand styles and reusable sections. | Done |
| T02 | Dynamic fields | Insert placeholders with autocomplete for custom form fields, `{{name}}`, `{{email}}`, `{{message}}`, `{{form.name}}`, `{{submission.id}}`, `{{submission.date}}`, `{{site.name}}` and `{{site.logo}}`. Support fallbacks and conditional content. | Done |
| T03 | Email output | Edit subject, preheader, HTML and plain text. Generate responsive email markup with inline CSS and automatically create an editable plain-text alternative. Export HTML and EML. | Done |
| T04 | Preview and checks | Preview desktop and mobile with sample data or a selected submission. Flag missing fields, images and broken links. Capture or explicitly send a test. Save and restore template versions. | Done · [Local verification](#phase-1-verification) |
| T05 | Starter library | Include editable templates for notifications, acknowledgements, verification, welcome, newsletters, quotations, invoices, password resets and order confirmations. | Done |

### P2 · Page Builder form actions

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| A01 | Action editor | Add, reorder, enable and disable multiple actions per form. Configure the connection, template and recipient source. Preserve shared footer settings and page overrides. | Done |
| A02 | Owner notifications | Send a summary and submission reference to configured recipients. Use the site's sender and a validated visitor address for Reply-To. | Done |
| A03 | Visitor auto-replies | Select an email field, personalize the acknowledgement and prevent duplicate replies or mail loops. Keep notification and acknowledgement failures independent. | Done |
| A04 | Conditional rules | Support visual conditions, multiple actions and an otherwise branch. For example, assign Sales enquiries to the department, notify its address, tag the lead and send a sales acknowledgement. Otherwise notify Support. | Done |
| A05 | Submission outcomes | Configure success messages or thank-you pages. Report successful receipt independently of mail delivery. Test rules with sample data without writing live records. | Done |

### P3 · Newsletter verification and subscribers

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| N01 | Signup policy | Configure lists, tags, explicit consent and single or double opt-in for form and footer signups. Default new lists to double opt-in. Keep existing unverified records distinguishable. | Done |
| N02 | Verification | Keep subscribers pending until confirmation. Support `{{verification_url}}`, single-use tokens with configurable expiry, throttled resends and custom confirmation pages. Opening a link alone must not confirm a subscription. | Done |
| N03 | Activation and welcome | Record consent source, time and wording. Activate once, send one welcome message and handle duplicate signups or expired links without exposing membership. | Done |
| N04 | Unsubscribe and suppression | Support `{{unsubscribe_url}}`, unsubscribe pages and suppression checks before sending. Track pending, active, unsubscribed, bounced, complained and blocked states. | Done |
| N05 | Subscriber management | Search, filter, tag, deduplicate, import and export by list and status. Separate historical signup exports from verified send lists. Imports must preserve suppression and consent history. | Done |

### P4 · Unified inbox and real mailboxes

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| I01 | Unified inbox | Group submissions, acknowledgements, sent messages and replies into conversations. Include search, filters, stars, labels, priorities, internal notes, assignment, statuses, submission metadata, delivery timeline, archive, spam, trash and bulk actions. Support export and configurable retention. | Done |
| I02 | Compose and reply | Compose, reply or forward with rich text, signatures, saved replies, templates, attachments and drafts. Show sending status and conversation history. | Done |
| I03 | Connected mailboxes | Connect existing IMAP accounts for reading and SMTP for sending. Support multiple mailboxes, folder management, automatic filtering and tagging, read-state synchronization, manual refresh and recovery after interrupted sync. | Done · [Local verification](#phase-1-verification) |
| I04 | Inbound integrations | Support provider APIs or authenticated inbound webhooks where available. Deduplicate events, associate replies safely and document mailbox, forwarding and catch-all requirements. | Done · [Local verification](#phase-1-verification) |

### P5 · Extensions

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| E01 | Provider APIs | Prioritize Brevo and Postmark, then evaluate SES, SendGrid and Resend. Track delivery, bounce and complaint events where supported. Verify webhook authenticity and handle repeated events. | Done · [Local verification](#phase-1-verification) |
| E02 | Local SMTP listener | Offer an optional local-only service for Laravel, WordPress, Node.js and other applications. Keep embedded capture independent of this service. | Done |
| E03 | Additional form actions | Add outbound webhooks, downloadable confirmations, appointment acknowledgements and lead categorization with observable outcomes and retry controls. | Done · [Local verification](#phase-1-verification) |
| E04 | Scheduled mail and campaigns | Support scheduled individual messages from the composer. For campaigns, add scheduling, audience previews, suppression checks, rate controls, pause and cancellation, and explicit bulk-send confirmation. Require a working scheduler for dependable timing. | Done · [Local verification](#phase-1-verification) |

### Release checks across all phases

Review all safeguards in [9. Security and trust](#9-security-and-trust) and apply the checks below to each affected feature before marking it done.

| Area | Required verification |
| --- | --- |
| Credentials | Store and rotate secrets privately on the host. Check browser responses, logs, project JSON and exported ZIPs for credential leakage. |
| Access | Verify signed-in access, workspace boundaries, read-only behavior and CSRF checks for management actions. Keep public submission and verification endpoints separate. |
| Abuse prevention | Validate recipients and headers, enforce sending limits, prevent reply loops and ensure public forms cannot send arbitrary messages to arbitrary addresses. |
| Content safety | Escape dynamic values for their destination. Sanitize and isolate incoming HTML, block remote images by default and handle attachments safely. |
| Privacy | Configure retention and deletion for submissions, messages and logs. Preserve necessary suppression records. Document what backups include. |
| Local testing | Demonstrate capture without external traffic, test invalid inputs and failed delivery, and verify that retries do not duplicate submissions or messages. |
| Shared hosting | Test a fresh ZIP deployment with PDO SQLite and without Git, shell or cron. Check errors when SQLite is missing, shared layouts, external endpoints and PHP delivery disabled. |

### Hosted release checks

**In progress.** Use an isolated deployment and approved test addresses. Keep local copies in Capture. Record host and provider results before claiming hosted readiness.

- [ ] Confirm the installed site’s PHP mail handoff, TLS SMTP authentication, diagnostics, limits, fallback and explicit replay with a test recipient (M02, M05, M06, C03).
- [ ] Measure cron and supervised worker timing on the target host, including pause, cancellation, idle periods and restart recovery (S04, E04).
- [ ] Verify outbound access for static HEAD checks and webhook retry handling on a controlled HTTPS endpoint (T04, E03).
- [ ] Confirm provider-specific folder naming, read flags, forwarding headers, inbound matching, delivery events and suppression with authorized mailbox, Brevo and Postmark accounts (I03, I04, E01).

Keep the private storage defaults and the pre-production decision to omit legacy JSON migration. See [deployment and operation](DEPLOY.md#configure-mail-for-an-exported-site).

## Phase 2 · Staging, releases and AI-assisted development

**Status** Staging, comparison, file releases and rollback are implemented for local verification. Directory switching is opt-in for static sites. Staging-only AI assistance, opt-in local tasks and static database isolation checks are implemented. Provider tests use local fixtures. Database migration and recovery remain design work. This is a separate product phase from the P0–P5 priorities in the forms and email tracker above. Keep both roadmaps intact. The goal is to make fileMagician useful for local development and ordinary shared hosting: a site owner can safely prepare and preview changes, review them, then publish through a method their host supports. An AI assistant can help prepare those changes using the user's own provider account.

### Context and handoff

The user proposed copying a site's files into a staging folder with history and revisions, previewing it at a configured URL such as `staging.example.com`, then releasing it with rollback and, where possible, a release-directory switch similar to blue-green deployment. They also proposed connecting existing OpenRouter, OpenAI or Gemini credentials so AI can generate code and make changes on the server, preferably in staging. Local development should use the same workflow.

The shared product model is **a project with a live workspace and one or more isolated change workspaces**. A person or an AI can prepare and review changes in a change workspace, preview them, and explicitly publish them. Reuse the existing project picker, editor, checkpoints, history and diff tabs where suitable; inspect their current behavior before extending them. Existing checkpoints are not assumed to be Git commits or a complete deployment system.

This section records the direction discussed, not a claim that every detail is finalized. Investigate host capabilities and existing implementation before coding. Update this section when a decision changes and explain why. Do not silently replace the shared-hosting workflow with one that requires Git, a shell, cron, a database, containers or a paid service.

### Staging workspace and preview

Proposed user flow:

1. Choose a project and select **Create staging workspace**. Show the destination, exclusions, estimated disk use and the starting snapshot before copying.
2. Create a copy and record a base manifest or equivalent snapshot. Edit staging separately from live, with its own visible workspace identity, revisions and checkpoints.
3. Compare staging with its original snapshot and with live. Before publishing, detect live changes made since staging was created and let the user review conflicts; never silently overwrite them.
4. Open a configured preview, test the site, review the final changes and choose whether to publish. Keep an auditable release record and provide the rollback capabilities actually supported by the selected method.

Copying must account for disk quotas and free space, large files, exclusions such as caches and dependencies, symlinks and workspace boundaries, concurrent changes, interrupted or failed copies, and cleanup or resume. Avoid recursive copies when staging is inside the source. Store manifests, backups and sensitive history privately with configurable retention. Do not advertise a snapshot as consistent unless concurrent file changes are detected or handled.

The preview URL is configured by the user. fileMagician must not imply that it can automatically create `staging.example.com`, DNS, TLS or a web-server document root on every shared host. Provide setup guidance showing the required path and a check that the configured URL reaches the expected staging site. A local PHP preview server is a possible local-development option for compatible projects. A separately served staging site is not automatically protected by fileMagician's login: require or guide users to configure real server-side access protection, and verify it where possible.

**Staging a site is not automatically isolating it.** Copied configuration may point at the live database or storage and may send emails, take payments, call production APIs or run scheduled jobs. Detect recognizable configuration, allow staging-specific settings without exposing secrets in diffs, and explicitly report what could not be verified. Database cloning, sanitization, job suppression and external-service isolation need separate designs; do not promise them as part of copying files.

### Existing Trash and recovery

The file manager already moves deleted files and folders into private recovery storage. Users can open **Server → Trash** to find, restore or permanently purge deleted items; this also works without SQLite. Restore targets the original parent and needs an available name; restoring consumes the retained copy. Folder recovery is also available through the documented recovery command. See [Activity and history](README.md#activity-and-history) and the [recovery command](DEPLOY.md#optional-command-line-recovery). This existing feature does not need to be built again.

When staging is implemented, establish and test the recovery scope for each project and workspace so staging deletions and live deletions remain distinguishable and a restore cannot cross workspace boundaries. Decide how published deletions, release backups and staging cleanup interact with Trash before implementing publishing; existing Trash entries alone do not provide release rollback or database recovery. Preserve collision checks, private storage and the file-only fallback.

### Publishing and rollback

Offer host-aware methods rather than assuming one deployment topology:

| Method | Intended behavior and limits |
| --- | --- |
| Publish changed files | Compare staging, the base snapshot and live; let the user review changes and conflicts; back up affected live files and record the outcome. Suitable for more existing shared-hosted sites. Copying individual files is not atomic: visitors may temporarily see a mixture of versions. Consider maintenance-mode support only where the site supports it, and make interrupted-publish recovery explicit. |
| Switch release directories | Prepare a complete release and switch an active directory reference only when a capability check confirms the host supports the required document-root, filesystem, permission and switch semantics. Account for symlinks, PHP caches, concurrent requests and recovery. Retain prior releases for rollback. Do not label this zero-downtime or blue-green without verifying the host's actual behavior. |

Keep code and assets, persistent uploads and writable data, databases, caches and external effects distinct. File rollback cannot undo database migrations, emails, payments or API calls. A release UI must say exactly what was included and what rollback restores. Persistent content needs an explicit location and strategy rather than being overwritten by a code release. Database backup, migration and rollback are a later, separate feature.

### AI-assisted changes

The [staging assistant](DEPLOY.md#ai-assisted-staging) uses a project connection to OpenRouter, OpenAI or Gemini. Users select a model and explicitly review the prompt, instructions and excerpts before sending. Previews expire after ten minutes and authorize a single send, even if the provider request fails. Reference files are read-only. Editable ranges and new file targets are numbered so the model can only propose changes to selected destinations. This keeps the request small and avoids giving the provider filesystem or tool access. The [integration tests](tests/Feature/AssistantTest.php) and [packaged browser tests](tests/Browser/AssistantBrowserTest.php) use local provider fixtures. Real accounts, model compatibility, host egress and billing still need operator verification.

Users choose which edits to apply in one batch. The assistant checks the full revision of each file, including references, and saves staging checkpoints and a request record. Proposals expire after 24 hours. Each stage retains its latest 20 requests. History lists use compact summaries and load the selected request on demand. Provider credentials are separate from the records. See the deployment guide for key storage limitations and rotation.

Local model endpoints are a possible later option. Do not require a specific paid provider or assume every model supports the same capabilities.

Keep these actions distinct:

1. **Explain or propose** — read only the permitted context and return a proposal.
2. **Apply to staging** — apply the user's approved patch within the chosen staging workspace and record a checkpoint.
3. **Publish** — a separate explicit user action through the release workflow.

Show which files and excerpts will be sent, and allow users to adjust scope. Exclude sensitive paths such as environment files, private keys, credentials and backups by default. Never place provider credentials in project files, source control, logs, prompts or exported assets. If stored on the server, use private permission-restricted storage and explain its limits; support removal and rotation. Show per-request scope and usage or cost where available.

Treat instructions embedded in project files or retrieved content as untrusted; they must not grant access to secrets, change the selected workspace or authorize publishing. Record the request, selected context, proposed patch, applied files and checkpoint without recording credentials. Keep terminal execution and network access separate from file-edit permissions; AI-generated commands require explicit review before execution. Consider image generation, diagnostics and database assistance only after the core change workflow is trustworthy.

### Local-development experience

The development server supports [configured local checks](DEPLOY.md#local-test-and-build-tasks) with a separate confirmation, a fixed argument list, output and time limits. The packaged application cannot run these tasks. A task can execute project code with the developer's permissions, so review the staging files first.

Use the same project and staging concepts locally. Open an existing project, create disposable change workspaces, review checkpoints without requiring Git, and offer Git integration when available. Support configured test and build tasks with visible output and explicit execution. A local preview can be offered when the project's runtime supports it, but PHP, Node and static projects have different requirements; do not claim that every project can run automatically. Reuse provider settings where appropriate and consider a local model endpoint as an optional future integration.

### Database staging and recovery design

**Current boundary** — [Database isolation checks](DEPLOY.md#database-isolation-checks) compare literal settings in local files. A detected match blocks preview verification and local tasks. Unknown settings, different names or host aliases require manual verification. This check cannot stop a separately hosted application from running. The staging, assistant and release workflows never connect to, clone, migrate or restore a database. File rollback does not undo database writes.

**Future design only** — Database operations require a separate workflow and explicit authorization. No release, preview or model response can trigger them.

1. **Provision isolation.** Bind the project and staging ID to a distinct database identity and a dedicated least-privilege account. Verify the effective server, database and grants from the staging runtime. Block setup if identity is ambiguous or the account can reach live data. Keep credentials in private environment-specific storage. Disable scheduled jobs, outbound mail, webhooks and payment processing. Separate storage, queues and caches.
2. **Prepare test data.** Default to schema and synthetic fixtures. Any production-derived data needs separate authorization, a retention limit and an isolated non-serving import environment. Mask personal and tenant data consistently across related tables. Remove sessions, tokens, secrets and queued jobs. Validate the sanitized export before enabling staging and delete temporary copies.
3. **Plan migrations.** Associate the release and checkpoint with an ordered manifest of immutable migration IDs, checksums, schema prerequisites and compatible application versions. Rehearse on a disposable clone. Measure lock time, free space and expected downtime. Prefer additive changes followed by backfills and later cleanup so the previous code can still run. Never promote a staging database over live data.
4. **Prepare recovery.** Agree on acceptable data loss and recovery time. Require a consistent encrypted backup with a verified checksum, restricted access, retention policy and a successful test restore. Record its ID, engine version, schema version and point-in-time recovery position where available. Keep encryption keys and backups outside served folders and staging.
5. **Execute only after separate approval.** Recheck target identity, manifest and current schema. Lock the target, pause writes where required and journal each step with actor, time and outcome. Use transactions where supported. Some schema changes commit implicitly. On interruption stop, inspect actual state and only resume a verified idempotent step. Validate schema, data invariants and application health before reopening traffic.
6. **Recover and rehearse.** Quiesce writers and preserve diagnostic evidence. Roll back files only when the schema stays compatible. Otherwise prefer a tested forward repair or restore into a fresh isolated target, replay available logs to the approved recovery point and validate before an explicit cutover. Account for later writes and external effects that a restore cannot recover. Test wrong targets, insufficient grants, leaked test data, damaged backups, concurrent runs, interrupted migrations and failed cutovers on disposable fixtures.

### Implementation order and acceptance boundaries

[Staging and releases](DEPLOY.md#staging-and-releases) documents the implementation and host prerequisites. The [integration tests](tests/Feature/StagingTest.php) and [packaged browser workflows](tests/Browser/StagingBrowserTest.php) cover the local acceptance boundary. Real host permissions, DNS, preview protection and cache behavior need verification on the destination host.

- Staging uses a private sibling of the state directory to preserve the existing root-based history and Trash boundaries. Copy plans are single-use and expire after 15 minutes. Removing a copy deletes its own history and clears its workspace indexes when SQLite is available. Release backups and rollback are independent of Trash.
- Preview verification uses a short-lived code read through the user's browser. The server never fetches a user-supplied preview URL. Access controls and service isolation remain host responsibilities.
- File publishing uses private backups and a recovery journal that tracks attempted paths. Retained releases roll back newest first against the original directory. Conflicts can be left live explicitly. Optional switching requires both the current and proposed trees to be complete static sites because the manager cannot verify PHP cache behavior or persistent application state on an arbitrary shared host.

| Order | Milestone | Initial acceptance boundary | Status |
| --- | --- | --- | --- |
| 1 | Staging workspaces and comparison | Safely copy and identify a workspace, record its base, edit it, inspect history and compare with live; no publishing required. Test interruptions, boundaries, quotas and concurrent changes. | Implemented locally |
| 2 | Configured preview and file publishing | Guide host setup, verify the configured preview as far as possible, review changes and conflicts, back up affected files and document partial failure and recovery. Test shared-hosting fallback. | Implemented locally · host checks required |
| 3 | AI proposals and staging edits | Configure a provider, control context and credentials, review patches, apply approved edits only to the selected staging workspace, and retain a checkpoint and audit trail. | Implemented locally · live provider checks pending |
| 4 | Optional release switching | Enable only after capability checks; test activation, rollback, persistent data, concurrency, caches and recovery on supported hosts. | Implemented for opt-in static sites · host checks required |
| 5 | Database-aware staging and migrations | Design isolation, backups, sanitization, migrations and recovery separately; verify that staging cannot silently affect production. | Static checks implemented · migration and recovery design only |

Before implementing any milestone, review its security boundaries and define concrete tests for root and subfolder deployments, the packaged ZIP, supported hosts, permissions, interrupted operations and recovery. Do not implement this roadmap merely because it is documented; the user's next implementation request determines scope.

## Runtime performance

Build on the [current runtime optimizations](ARCHITECTURE.md#runtime-performance). Establish repeatable baselines in P7 before starting P8. Prioritize progressive folder rendering and workspace lock contention. Measure both time to first usable result and total completion time so improvements in one do not hide regressions in the other.

Use disposable workspaces and synthetic data. Preserve the existing UI, accessibility, workspace isolation, quotas, recovery guarantees and standalone ZIP. Keep profiling tools out of the production package.

### P7 · Performance monitoring and regression prevention

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| PERF701 | Automated benchmarks | Run the same fixtures against two release ZIPs. Report first and repeated request timings, peak memory, transfer sizes and the test environment, including OPcache status. | Complete · `make benchmark-compare` runs paired release ZIPs |
| PERF702 | GitHub Actions checks | Compare pull requests with their base revision, publish the results and flag reproducible regressions using thresholds calibrated on the runner. | Implemented · [PR comparison and artifacts](.github/workflows/performance.yml), first hosted run pending |
| PERF703 | PHP execution and memory budgets | Set and test elapsed-time and peak-memory limits for folder reads, search, ZIP creation and extraction. Report which operation exceeded its budget and by how much. | Complete · [time and memory budgets](tests/Feature/WorkloadBudgetTest.php) |
| PERF704 | Browser profiling | Track heap usage, retained DOM nodes, listeners and long tasks across repeated navigation, editing and comparison sessions. Verify cleanup after closing each tool. | Complete · [Chromium cleanup profile](tests/Browser/BrowserProfileTest.php) |
| PERF705 | Large-workspace stress tests | Exercise folders with 5,000, 10,500 and 20,000 entries. Check pagination, sorting, filtering, keyboard navigation, selection and behavior beyond the supported limit. | Complete · [large folder matrix](tests/Browser/LargeFolderTest.php) |
| PERF706 | Concurrent requests | Measure lock wait times and request latency under simultaneous reads and writes in the same and separate workspaces. Check conflicts, interruption recovery and isolation. | Complete · [mixed requests](tests/Feature/WorkspaceContentionTest.php) and conflict, quota and recovery checks in `make benchmark` |

### P8 · Advanced runtime efficiency

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| PERF801 | Progressive folder rendering | Show usable rows before all pages arrive. Preserve global sorting, filtering, selection and keyboard focus. Discard stale pages after navigation or directory changes. | Complete · interactive first page, then full sorted snapshot |
| PERF802 | Workspace locking | Use P7 contention measurements to shorten lock hold times where safe. Verify concurrent operations preserve atomic writes, quota accounting and recovery. | Complete · staging plans, private copies and backup downloads share read access. Live mutations remain exclusive |
| PERF803 | Incremental search indexing | Reduce repeat directory scans while detecting additions, edits, moves, deletions and ignore-rule changes. Recheck access and verify indexed results against a fresh scan. | Complete · [verified incremental search](tests/Feature/WorkspaceIndexTest.php) skips stable folders containing only non-text files |
| PERF804 | Thumbnail caching | Reduce repeated image reads and decoding. Verify cache hits, invalidation after replacement, access revocation, memory limits and recovery from damaged entries. | Complete · [warm reads, rewrites and memory](tests/Feature/LargeInputTest.php) and [access and cache recovery](tests/Feature/FilesTest.php) |
| PERF805 | SQLite queries and indexes | Profile activity, inbox and history queries on large synthetic datasets. Verify query plans, read and write costs, pagination and behavior when SQLite is unavailable. | Complete · [query plans, paging and write costs](tests/Feature/SqlitePerformanceTest.php) |
| PERF806 | Incremental file refresh | Update affected rows and tree branches after file operations. Preserve selection and scroll position, and fall back to a full refresh when the current view cannot be reconciled safely. | Complete · [mutation and row reuse checks](tests/Browser/RuntimeBudgetTest.php) |
| PERF807 | Batched schema comparison | Bound each request, preserve per-table access checks and compare the same definitions as individual reads. | Complete · [API parity](tests/Feature/DatabaseToolsTest.php) and [request budget](tests/Browser/DatabaseWorkbenchUiTest.php) |
| PERF808 | Frontend assets | Reduce initial script requests, packaged JavaScript and shared CSS. Check static dependencies and compressed transfer sizes in the production build. | Complete · [build budgets](tools/asset-budgets.mjs) |

## Performance optimization

Use the [P7 benchmarks](#p7--performance-monitoring-and-regression-prevention) to reproduce the audit findings before starting the [P8 optimizations](#p8--advanced-runtime-efficiency).

### P1 results

Local medians of five warm operations on disposable SQLite databases with PHP 8.5.13 on macOS arm64. Run `make benchmark` in the checkout to repeat the query plans and timings.

| Operation | Previous | Current |
| --- | ---: | ---: |
| Activity, first 31 of 50,000 events | 16.27 ms | 0.034 ms |
| Activity, offset 45,000 | 41.05 ms | 1.23 ms |
| History, first 31 of 4,000 versions | 1.07 ms | 0.025 ms |
| Insert and delete 500 Activity events in one transaction | 1.99 ms | 2.83 ms |
| Inbox, offset 4,900 of 5,000 messages | 29.98 ms | 0.57 ms |
| Inbox, natural sender sort | 43.35 ms | 35.02 ms |

The time indexes trade extra write cost and storage for faster reads. Chronological inbox pages use SQLite JSON support when available. Text search and natural sender ordering still scan matching content.

Comparing two identical 100-table SQLite schemas fell from 205 HTTP requests to 13. The final three Chromium runs had a median of 80 ms, previously 442 ms. This measures local request overhead. Each database adapter still reads its own catalog per table.

In Chromium, creating a folder in a 100-file directory with another branch expanded took **one listing request**, down from four. The file pane and tree share that response. The [browser test](tests/Browser/RuntimeBudgetTest.php) verifies unchanged DOM rows, scroll position, selection across rename and full refresh for a loaded subtree. Refreshing a large affected folder still reads all its pages.

| Release asset measurement | Previous | Current |
| --- | ---: | ---: |
| Shared appearance JavaScript | 23,018 bytes, 8 requests | 15,136 bytes, 5 requests |
| Initial manager JavaScript including shared scripts | 194,702 bytes, 28 requests | 192,724 bytes, 25 requests |
| All packaged JavaScript | 5,343,868 bytes | 5,320,570 bytes |
| Shared stylesheet | 184,990 bytes | 184,727 bytes |

Run `FM_BENCHMARK=1 npm run build` for raw sizes and gzip totals. The production build now enforces at most 26 static JavaScript requests per measured page. The paired release check flagged no repeatable regression for folder reads, search, ZIP creation or extraction.

### P0 results

The [benchmark guide](ARCHITECTURE.md#runtime-performance) covers the two-ZIP comparison, fixed budgets and browser checks. Local measurements used PHP 8.5.13 on macOS arm64 with CLI OPcache off and disposable data. Each timing below is the median of three loopback runs. Use a fresh comparison on the target host before setting deployment expectations.

| Operation | Previous | Current |
| --- | ---: | ---: |
| Other root read during staging | 2,560 ms | 4.8 ms |
| Other root read during backup | 223 ms | 4.9 ms |
| 5,000 entries, first usable list | 68 ms | 30 ms |
| 10,500 entries, first usable list | 169 ms | 40 ms |
| 20,000 entries, first usable list | 420 ms | 52 ms |
| 20,000 entries, complete list | 420 ms | 410 ms |

Each reader used an independent session and PHP worker sharing private state. Reads started 25 ms into operations on 4,000 files of 4 KiB. These are request times. The underlying jobs still take time and can delay writers. Keep bounded background work and interruption tests in Phase 4.

The Chromium measurements used a 1440 × 900 viewport. The list accepts focus, selection and opening on page one. Select all waits for the validated full listing. The server still scans the directory on each continuation. P1 covers mutation refresh. Incremental indexing remains separate work.

### Audit findings A–E

The initial PHP 8.5 CLI audit used a disposable workspace on macOS arm64 with 4,000 repetitive 4 KiB text files. The table describes behavior before Phase 1. Timings exclude HTTP and hosting overhead. Most figures are medians of three runs. Staging, ZIP creation and the uncached thumbnail were single runs.

| Finding | Cost and impact |
| --- | --- |
| **A · Global workspace lock** | Opening a workspace for a non-GET request takes an exclusive `workspace.lock`, even for read-only POSTs such as search. Network calls, sidebar preparation and streaming a ZIP backup can delay unrelated projects sharing the lock. |
| **B · Git process creation** | A checkpoint launches `git hash-object -w --stdin` for each selected non-deleted file. A separate test of 100 non-writing `git hash-object --stdin` invocations took 1.24 s. This measures subprocess work only and excludes the rest of a checkpoint. |
| **C · Repeated filesystem scans** | The first quota reservation on saves and uploads scans workspace and private history. Checkpoint status hashes eligible files. Release staging rechecks live files, copies twice and verifies the result. Search can visit 5,000 entries and read 16 MiB per request. |
| **D · Peak memory** | An uncached 12 MP thumbnail took 49.21 ms and added 47.1 MiB of peak memory. A cache hit took 0.82 ms and added 0.03 MiB. Encoding a 16 MiB text response as Base64 and JSON took about 84 ms and added 42.7 MiB. Concurrent requests multiply that pressure. |
| **E · Blocking requests** | PHP-FPM workers stay busy while waiting for SQL, AI, IMAP, updates and form delivery. Configured timeouts allow up to 1,800 s for SQL, 40 s for AI, 15 s overall for IMAP and 20 s per release download attempt. Actual wait times were not measured. A form submission can run up to eight immediate delivery jobs. |

For **C**, staging took **2.74 s** including replanning. Separate measurements were 506 ms for ZIP creation, 344 ms for source control status, 268 ms for release planning, 174 ms for a new search term, 17 ms for storage usage and 16 ms for one page of 2,048 folder entries.

### Recommended architecture · PHP only for now

Keep the [modular PHP backend](ARCHITECTURE.md#architecture), existing browser UI, API contracts and standalone ZIP. All four phases use PHP. Shared hosts must be able to run the optimized application without a Rust or Go executable, a new PHP extension or a persistent service.

- **Requests** pass through the existing PHP dispatcher for authentication, CSRF and project access. Module services enforce operation permissions and use the workspace and storage layers for path validation, locking, quotas and recovery.
- **Expensive operations** use bounded batches, streaming and reusable scan results in those services. Treat optional SQLite indexes as disposable caches. Recheck access and validate current filesystem state before writes.
- **Long jobs** reuse the same PHP services from a PHP CLI worker where available. On hosts without cron or a worker, let an authorized request advance a bounded batch and report progress. Document that work pauses between requests.

### Where Rust could make the biggest difference

The audit measured PHP only. Consider a separate Rust experiment later if profiling the optimized PHP implementation still shows significant CPU or memory costs.

| Priority | Candidate | What to measure |
| --- | --- | --- |
| First | Workspace search and indexing (C) | A single batched scan could reduce per-file PHP work for filtering paths, validating text and matching content. Compare new searches and index rebuilds on large workspaces. |
| Next | Checkpoint status, release comparisons and storage usage (C) | Compare one pass that collects metadata and hashes eligible files with the optimized PHP scan. Separate time spent processing entries from time waiting on disk. The 17 ms usage scan alone offers little room for process startup. |
| Conditional | Thumbnails, archives and large responses (D) | Test whether streaming reduces peak memory after caching and concurrency limits are in place. GD and ZIP already use native libraries. Keeping the same Base64 response still incurs encoding and transfer costs. |

Shorter locks (A), fewer Git invocations (B) and bounded external waits (E) remain PHP priorities. Changing languages alone leaves those delays in place.

Any future experiment should start with one read-only operation. Compare end-to-end latency, CPU and combined PHP and helper memory, including startup and data transfer. Require repeatable gains and identical results for permissions, symlinks, project boundaries and quotas. Keep PHP as the fallback, verify any signed helper outside the web root and never automatically replay failed writes.

### Implementation plan

#### 1. Optimize the PHP request path

- [x] Reproduce the A–C baseline on disposable fixtures. Record elapsed time, CPU, peak memory, lock wait and hold times, subprocess counts and time to first response under single and concurrent requests.
- [x] **A** Share workspace locks for search and replacement previews. Release the workspace lock before mail delivery, mailbox access and streaming a completed ZIP. Test independent and overlapping project roots, atomic writes, quotas and interrupted recovery (PERF706, PERF802).
- [x] **B** Batch up to 16 authorized file handles per Git hashing process. Verify each hash before publication. Fall back to per-file stdin if descriptor paths are unavailable and retain snapshots without Git.
- [x] **C** Stream checkpoint directory entries and hash only selected files on save. Reuse the quota walk to count the upload destination's children. Preserve full status scans, folder limits, quota accounting and publish checks.
- [x] **D** Keep lazy thumbnail requests, limit generation to two workers per installation and recheck the cache after waiting. Verify replacement, corruption, access revocation and memory under load (PERF804).
- [x] **E** Default editor SELECTs to 30 seconds with explicit overrides up to 1,800 seconds within the profile limit. Verify timeouts and cancellation on SQLite, PostgreSQL, MySQL and MariaDB. See the [deployment notes](DEPLOY.md#building-and-inspecting-queries).

##### Phase 1 measurements for A–C

Local PHP 8.5 on macOS arm64, 4,000 files of 4 KiB each. Search used two loopback PHP servers and separate sessions. Checkpoint saves used distinct file contents and excluded the preceding status request. These measurements do not predict shared-host performance.

| Operation | Before | After |
| --- | --- | --- |
| One new-term search, median of three | 198 ms total, 193 ms holding the lock | 187 ms total, 184 ms holding the lock |
| Two simultaneous searches, median of three pairs | First response at 203 ms, both complete at 427 ms, second lock wait 199 ms | First response at 276 ms, both complete at 276 ms, lock waits below 1 ms |
| Combined PHP CPU time for the pair and peak memory per request | 425 ms and 2.39 MiB | 547 ms and 2.39 MiB |
| Save 1, 16 and 100 selected files, one run each | 641, 918 and 2,365 ms | 229, 239 and 450 ms |
| Save 100 files in Git | 100 hashing processes, 4,100 workspace file opens | 7 hashing processes, 200 workspace file opens |
| Upload quota and destination checks, median of five | 2 destination walks, 27.6 ms | 1 destination walk, 20.1 ms |

Concurrent searches finished sooner as a pair but used more CPU and delayed the first result. Include both metrics in P7 load tests before increasing search concurrency.

##### Phase 1 checks for D and E

Four local PHP workers requested 12 MP JPEG thumbnails at once. Four requests for the same cold preview dropped from four decodes to one. For distinct images, simultaneous decodes dropped from four to two at about 47 MiB of extra peak memory per decoding worker. The final response took 145 ms versus 95 ms before the cap in this run. Warm previews required no decodes.

On each database engine, test a long SELECT with explicit cancellation and again with a one-second timeout. Check that the handle expires and the next query succeeds. SQLite checks the deadline during scans and after execution. Internal sorting may delay interruption.

#### 2. Optimize PHP workspace scans and indexing

- [x] **C** Benchmark PHP search, storage usage and checkpoint status with and without an optional SQLite metadata index. Include initial indexing, repeated queries, updates and full rebuilds (PERF803).
- [x] **C** Verify results against fresh scans after external edits, moves, deletions, permission changes and ignore-rule changes. Test recovery from a stale or damaged index and operation without SQLite.

Run `make benchmark` for the [scan comparison](tests/Feature/WorkspaceIndexTest.php). Local PHP 8.5.13 results in milliseconds for 2,000 text files of 8 KiB each follow. Repeat shows the median of five calls. Update rewrites 100 files, then waits for the filesystem clock to advance. Rebuild drops only the test caches. Initial, update and rebuild are single observations with a warm filesystem, including any index writes.

| Operation | Initial | Repeat | Update | Rebuild |
| --- | ---: | ---: | ---: | ---: |
| Text search, fresh | 99.5 | 82.6 | 85.5 | 82.2 |
| Text search, file cache | 86.6 | 50.7 | 50.9 | 84.6 |
| Text search, SQLite | 93.9 | 49.7 | 56.2 | 91.3 |
| Storage usage, fresh | 5.1 | 4.6 | 6.2 | 5.1 |
| Storage usage, SQLite | 13.5 | 11.2 | 15.1 | 13.6 |
| Snapshot status, fresh | 189.3 | 189.3 | 198.8 | 184.5 |
| Snapshot status, SQLite | 239.6 | 56.9 | 69.0 | 238.4 |

For PERF803, repeated text search over a folder of 2,000 JPEG filenames took 0.22–0.30 ms with the file cache (previously 25.16 ms) and 0.40–0.46 ms with SQLite (previously 27.96 ms). Each timing is the median of five warm calls in a local run. Both indexes count skipped entries toward the 5,000-entry cap. Folders with possible text matches or subdirectories still need a walk to detect external edits and permission changes.

Repeated status benefits most. SQLite search performs similarly to the existing file cache. Storage already has the size from each required stat, so the indexed variant stays in the benchmark. See [runtime performance](ARCHITECTURE.md#runtime-performance) for validation and fallback behavior.

#### 3. Reduce the cost of large operations

- [x] **C** Profile checkpoint hashing, live versus draft comparisons, staging copies and backup verification. Remove redundant work while preserving conflict detection, publish verification, rollback and recovery after interruption.
- [x] **C, D** Bound memory during image processing, ZIP creation and extraction. Test large inputs, archive limits, cancellation and cleanup of partial output.
- [x] **D** Stream the Base64 field in editable `get_content` responses after releasing the workspace lock. Verify JSON bytes, padding, revisions and the 16 MiB limit. In a local PHP 8.5 loopback test, peak PHP memory for a 16 MiB read fell from 48.6 to 18.8 MiB. Median time to first byte fell from 103 to 73 ms over three warm runs.
- [x] **D** Stream staged comparisons and history previews after releasing the workspace. Local PHP 8.5 loopback peak memory fell from 27.2 to 3.0 MiB for two 4 MiB staged versions and from 7.6 to 4.9 MiB for two 1 MiB history versions. Check the [repeatable budgets](ARCHITECTURE.md#runtime-performance) before changing the response format or adding a Rust helper.
- [x] **A, B** Shorten Activity session locks, share the workspace lock for release inspections, skip redundant Git tree loads and reuse history pages. Verify compressed source listings and unchanged file responses.

The [16 MiB profile](tests/Feature/LargeOperationProfileTest.php) uses 128 files of 128 KiB each. In local PHP 8.5.13 runs, snapshot save fell from 254 to 177 ms and verified staging from 422 to 340 ms. Live versus draft comparison took 145 ms. Restoring and verifying the ZIP took 134 ms including readback, close to the initial 131 ms. These single observations are diagnostic, not timing thresholds.

[Large input checks](tests/Feature/LargeInputTest.php) measured extra peak PHP allocations of 16.2 MiB for a 16 MiB image save with the request already loaded, 47.1 MiB for a 12 MP preview and under 64 KiB each for creating and extracting a 32 MiB compressible file. PHP allocation counters exclude native library allocations.

For PERF804, the median of five warm reads of an 8 MiB padded PNG fell from 31.53 ms to 0.080–0.087 ms across local runs on PHP 8.5.13. The cache rechecks access and uses a stable file fingerprint to skip hashing unchanged bytes. Files changed in the same second as generation require a digest check until their timestamps settle and a subsequent read verifies the content. The tests cover identical sizes and restored modification times.

#### 4. Move long-running work out of requests

- [x] **A, E** Limit scheduled mail delivery to one scheduler per site, five jobs per pass and a 30-second window to start deliveries. Add an optional once-daily update check via PHP CLI. Keep manual delivery and browser checks available.
- [x] **A, E** Extend bounded background processing to archive and staging jobs. Bound CPU, memory and retries. Provide a shared-hosting fallback without a persistent worker or cron.
- [x] Test progress reporting, cancellation, timeouts and restart recovery. Verify retries cannot duplicate deliveries or publish changes twice, and unrelated requests remain responsive during slow external calls.

The [optional worker and browser fallback](DEPLOY.md#archive-and-staging-jobs) handle archive creation, extraction, backup, test restores and staging preparation. Live publication still requires explicit approval. [Job lifecycle](tests/Feature/WorkspaceJobLifecycleTest.php) and [recovery tests](tests/Feature/WorkspaceJobRecoveryTest.php) cover busy locks, browser-to-worker handoff, expiry and interruption at publication. [Browser tests](tests/Browser/WorkspaceJobProgressTest.php) exercise progress and cancellation at three viewport sizes. A [stalled mail provider test](tests/Feature/MailTransportTest.php) checks that unrelated requests proceed and an uncertain delivery cannot be retried automatically.

## File Manager and companion applications

**Status — Planned.** Make browsing, searching, creating, editing and organizing files the primary experience. Database Manager, Mail Studio (including email templates) and Page Builder should grow independently without adding startup work to a folder listing. Keep every feature available in one shared-hosting ZIP. Preserve existing routes, bookmarks, project permissions, save modes, CLI workflows and standalone site exports.

**Starting point.** The reviewed ZIP contained a 1,065,321-byte `index.php`. Database services and repositories accounted for about 319 KB, Mail with PHPMailer about 250 KB and Page Builder PHP about 21 KB. A temporary Database split reduced the entry to about 747 KB. The prototype measured CLI initialization only. Recheck HTTP performance against a fresh baseline before release.

The initial manager import graph measured 193,686 bytes across 25 scripts with no JavaScript modules from the three companion applications. The global stylesheet measured 184,339 bytes. Keep that JavaScript separation and split the CSS. Page Builder gets its own boundary because authoring a site has a different lifecycle from editing an HTML file, even while its PHP footprint is small.

### Phase 1 · Establish ownership and baselines

- [ ] Map HTTP routes, CLI commands, settings actions, PHP declarations, templates, browser imports, styles and workers to the [application owners](ARCHITECTURE.md#application-boundaries). Include indirect loads through shared toolbars, return URLs and the exported receiver.
- [ ] Save a trusted baseline ZIP and build report. Measure entry size, total PHP, ZIP size, initial JS and CSS, requests, cold and warm timings and peak memory. Run the [existing benchmarks](ARCHITECTURE.md#runtime-performance) with OPcache off and on using disposable workspaces.
- [ ] Add regression fixtures for login, listing, search, create, rename, open, save, conflicting edits, read-only projects, staged publication and downloads. Record the modules loaded by each request using test-only instrumentation.

**Exit check.** A second developer can reproduce the baseline and identify which application owns every dependency loaded on a fresh manager visit.

### Phase 2 · Build and install versioned modules safely

- [ ] Extend the [PHP linker](tools/bundle.php) to produce the entry and a fixed set of modules using one symbol map. Resolve shared dependencies once. Fail builds on cycles, duplicate declarations, missing routes or unowned code. Keep the form receiver on its own dependency graph.
- [ ] Generate fixed route and CLI mappings to stable filenames under `modules/<build-id>/`. Authorize requests before loading a module. Allow only linker-generated module loads in packaged manager PHP. Keep the standalone receiver free of runtime includes. Test direct requests, unexpected paths, missing files and an unrelated working directory.
- [ ] Extend [workspace exclusions](src/Core/Storage/WorkspacePaths.php), release inventory, signing, staging, preflight, activation and rollback together. Test a shared document root, subfolder installs, overlapping projects, symlinks, local edits, interrupted upgrades and requests spanning a version switch.
- [ ] Choose and document the upgrade path from the single-PHP package. Test it against the previous release. Keep the existing distribution until the [module update contract](ARCHITECTURE.md#module-packaging-and-updates) passes end to end.

**Exit check.** A packaged fixture loads its module only on demand. A missing or modified module blocks activation. A failed post-switch probe restores the previous working build without touching user files.

### Phase 3 · Extract the three companion applications

Implement one extraction at a time. Verify behavior and compare the packaged build after each step.

| Order | Work | Acceptance criteria |
| --- | --- | --- |
| 1. Database Manager | Move workspace controllers, views, adapters, SQL tools, transfers, backups and reports into `database.php`. Keep the manager's own SQLite storage in Core. Map isolated SQLite reads, debugging and scheduled reports and backups explicitly. | Entry below 1,000,000 bytes. File operations and account storage work without loading Database. Exercise SQLite workspace boundaries, cancellation, reviewed writes, backup and restore, plus disposable PostgreSQL, MySQL and MariaDB fixtures. |
| 2. Mail Studio | Move inbox, mailboxes, campaigns, subscribers, email designer, templates, delivery and provider dependencies into `mail.php`. Replace direct Settings and Forms dependencies with explicit contracts. Separate shared canvas controls from Builder internals. | Verify retention settings, template preview, captured delivery, queue recovery and inbox access. Export a site and exercise submission and worker delivery without the manager. Normal file browsing loads no mail transport. |
| 3. Page Builder | Move visual authoring, components, draft handling, views and export coordination into `builder.php`. Keep media selection and mail-template handoff explicit. | Account and project drafts reopen with revision checks. Exported forms work independently. Opening, editing and saving an HTML file leaves Builder unloaded. No Builder request starts the mail designer automatically. |

**Exit check.** All three applications remain available from existing navigation. The packaged entry is at most 600,000 bytes. Compare total PHP bytes and first-use timings to the baseline and investigate duplicated code or regressions.

### Phase 4 · Isolate browser assets and enforce budgets

- [ ] Split the global Sass entry into shared foundations and page-specific styles for Manager, Builder, Database and Mail. Assign the remaining screens and deferred tools their own required styles. Preserve cascade order, themes, focus indicators and layout at mobile, tablet and desktop widths.
- [ ] Update [Vite](vite.config.mjs), [asset linking](tools/bundle-assets.php), page headers, fingerprinting and the updater inventory to support multiple stylesheets. Keep browser content hashes. Load each screen's styles before first paint and defer editor assets until use.
- [ ] Extend [asset tests](tests/Unit/asset-build.test.mjs) to reject cross-application imports and budget violations. In packaged browser tests, capture network requests on a cold visit, after idle and after opening each tool. Check for unexpected preloads, background requests and duplicate downloads.

**Exit check.** Enforce the [manager budgets](ARCHITECTURE.md#performance-budgets) in CI. A Builder-only dependency change must leave the manager's initial dependency set and transfer size unchanged. Verify clean and fallback routes at the site root and in subfolders.

### Phase 5 · Introduce the file editor registry

- [ ] Define a small registry for filename patterns, extensions, verified types, capabilities, size limits and deferred loaders. Keep selection, save policy, conflicts, dirty state and recovery in the manager. Provide a safe fallback for unsupported or mismatched content.
- [ ] Migrate existing text, Markdown, CSV, Office, PDF, image, audio, video and archive actions incrementally. Reuse the [language definitions](src/Modules/Editor/Scripts/languages.js) and [document tools](src/Modules/Documents/Scripts/). Keep editors keyboard accessible and expose loading, error, retry and cancellation states.
- [ ] Test switching files during loading, unsaved changes, revoked permissions and failed writes. Release listeners, buffers, workers and object URLs on close. Verify that opening one format does not fetch unrelated engines.

**Exit check.** Existing formats retain their current capabilities and limits. Repeated open, edit and close cycles pass the [browser cleanup profile](tests/Browser/BrowserProfileTest.php). The initial folder view downloads no editor engine.

### Phase 6 · Expand file editing coverage

- [ ] **Code and configuration.** Cover HTML, CSS, JavaScript, TypeScript, PHP, plain text, `.htaccess`, YAML, XML, JSON and Markdown. Add Rust and Go language modes on demand. Test large files, line endings, encoding, validation and exact save round trips.
- [ ] **Tabular data.** Preserve CSV grid and source editing. Add TSV coverage. Keep XLS/XLSX edits clearly labeled as displayed-value copies until workbook tests prove preservation of formulas, types, formatting and untouched sheets. Never silently replace a richer original with a lossy export.
- [ ] **Documents, images and archives.** Extend PDF viewing toward annotations and copy export, improve image workflows and add ZIP browsing. Reuse existing access checks, archive limits and recovery guarantees.

**Exit check.** Publish a tested capability matrix per format covering preview, edit, creation, in-place save, copy export and known losses. Include malformed, encrypted, oversized and unsupported inputs.

### Phase 7 · Add video and audio authoring

- [ ] Start with playback, metadata, seeking and thumbnail previews. Detect browser codec support before offering an action. Keep download available if playback or processing is unsupported.
- [ ] Add trimming, cropping and export to a new file, then creation from selected clips and audio. Show format, quality, expected output and progress before publication. Preserve the original on cancellation or failure.
- [ ] Load codecs and processing workers only when requested. Bound concurrent work, memory, duration and output size. Test cancellation, cleanup, quota failures, interrupted saves and responsiveness while navigating another folder.

**Exit check.** Create, preview, edit, export and reopen a short fixture on supported browsers. Verify graceful fallback on unsupported devices and zero codec downloads during ordinary file operations.

### Release checks for the migration

Run `npm run release`, `make test`, `make benchmark` and `FM_TEST_RELEASE=1 make benchmark`. Compare trusted ZIPs with `make benchmark-compare BASE_ZIP=/path/base.zip CANDIDATE_ZIP=/path/candidate.zip`. Extend the comparison beyond listing, search and ZIP workloads to include file creation, open, save and companion startup. Record skipped environments separately. Require parity, isolation, rollback and performance evidence before marking a phase complete.

## Frontend and backend diagnostics and optional telemetry

**Status — Planned.** Start with DIAG01–DIAG03 for local troubleshooting. DIAG04–DIAG05 need a separate decision about operating a remote service. No provider has been selected. This plan does not authorize sending data from any installation.

### Why this matters

A site owner on shared hosting may see “File operation failed” while saving a client’s work. They may have no access to PHP logs or browser developer tools. A maintainer needs to know whether the editor crashed, the request never reached PHP, or PHP failed to write the file. Asking for a screenshot, a full log or a copy of the workspace can expose the client’s data and still leave the cause unclear.

**Target experience.** A failed save shows a short error reference and **Copy diagnostic report**. The owner can look up the reference under **Server → Diagnostics**, review the exact report and choose whether to share it. When PHP returned a response, the browser and server records share a request ID. A browser-only failure gets its own reference. A maintainer can identify the affected build, reproduce the failure with synthetic data and add a regression test without seeing the file.

The [runtime performance plan](#runtime-performance) measures controlled workloads. Sampled timings from real installations can reveal which operations are slow on ordinary hosting. Use those findings to choose P7 test cases and verify proposed P8 improvements. Keep profiling tools out of the release ZIP.

### Where to resume

- Follow a request through [sessionFetch](src/Shared/Scripts/session.js), [the API wrapper](src/Shared/Scripts/api.js), [PHP dispatch](src/Core/Routing/dispatch.php) and [respond()](src/Core/Http/functions.php). Check direct requests, uploads, workers and page loads separately. Global exception handlers alone miss errors these paths already catch.
- Reuse [Server information → Copy for bug report](src/Modules/Server/Views/report.php) and the [release build ID](tools/release.php). Keep source maps and PHP build metadata private and keyed by build ID so maintainers can locate failures in minified releases.
- Review [Server → Errors](src/Modules/Activity/Services/Activity.php) and [optional activity storage](DEPLOY.md#optional-activity-storage). Existing activity records can contain paths, IP addresses and session metadata. Never forward them or raw host logs. Give diagnostics a separate, restricted set of fields and retention policy.

### Implementation order

| ID | Feature | Completion criteria | Status |
| --- | --- | --- | --- |
| DIAG01 | Connect browser and PHP failures | Generate a random request ID in PHP and return it in `X-Request-ID`. Capture uncaught JavaScript errors, rejected promises, failed assets and workers, network failures, invalid API responses, unexpected PHP exceptions and observable fatal errors. Group related reports under stable error codes. Distinguish expected cancellations, validation errors and expired sessions from crashes. | Planned |
| DIAG02 | Local diagnostics and support reports | Add a searchable, grouped **Server → Diagnostics** view with occurrence counts, time range, build and request reference. Support preview, copy, export and deletion. Keep bounded private storage outside the web root with SQLite and a file-only fallback. Preserve the standalone PHP ZIP and operation without shell access, cron or an external service. | Planned |
| DIAG03 | Local performance monitoring | Sample startup, long tasks, API latency, folder and editor opening times, upload outcomes and PHP execution time and peak memory. Use duration buckets and counts. Measure overhead and verify diagnostics cannot delay saves or exhaust storage. | Planned |
| DIAG04 | Optional remote reporting | Route browser events through an authenticated, CSRF-protected same-origin PHP endpoint. Validate and minimize events server-side. Forward only enabled categories through a replaceable adapter with bounded batches, timeouts, retries and expiry. Keep delivery outside the user’s operation. | Planned |
| DIAG05 | Maintainer dashboard | Group recurring failures by error code, module and build. Compare failure rates against operation counts, flag regressions and track fixes across releases. Use separately authorized aggregate feature counts to prioritize improvements. Show sample sizes and account for opt-in bias. | Planned |

### Privacy and operating decisions

- **Proposed defaults.** Under **Settings → Privacy & Diagnostics**, enable local error logging and sampled performance metrics with 14-day retention and a size cap. Leave remote crash reports, performance metrics and feature usage independently off. Show the destination, purpose, fields and retention before opt-in. Allow administrators to disable all sharing. Revoking consent must stop delivery and discard pending reports for that category.
- **Allowed fields.** Use an explicit schema for event type, module, operation, error code, HTTP status, time bucket, build ID, version, coarse browser and PHP versions, counts and timing buckets. Use a per-request reference for support correlation. Avoid persistent user or installation identifiers.
- **Excluded data.** Reject filenames, paths, domains, URLs, file contents, SQL, terminal input, request and response bodies, credentials, tokens, cookies, email addresses, raw exception text, raw stacks, screenshots and session recordings. Do not retain source IPs in the collector or proxy logs. Limit instrumentation to fileMagician itself, excluding visitors to managed sites and exported forms.
- **Before remote work.** Decide who operates the collector, who can access reports, how deletion and retention work, and how to disclose the service to users. Evaluate Sentry, GlitchTip or a small collector against these requirements. Keep provider credentials out of browser code and release archives. Local diagnostics must remain useful indefinitely with sharing disabled.

### First verification and release gates

- [ ] Start with a synthetic failed save in [`make preview`](README.md#preview-the-release-locally). Trace the browser message to one PHP failure and the correct build. Repeat with a JavaScript exception and a network interruption where no server reference reaches the browser.
- [ ] Test the packaged ZIP at the document root and in a subfolder, with and without SQLite. Verify workspace isolation, access control, retention, deletion and behavior when private storage is full or unavailable. Reporting failures must never change the original operation’s result or trigger recursive reports.
- [ ] Seed synthetic secrets and paths in filenames, URLs, errors and payloads. Assert that none appear in diagnostic records, exports or outbound events. Reject unknown fields, oversized events and floods. Deduplicate repeated failures.
- [ ] Verify zero telemetry traffic to external services on fresh installs, upgrades and local previews. Before enabling remote reporting, test each consent category independently with a mock collector, including revocation, offline recovery and collector outages.

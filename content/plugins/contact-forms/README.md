# Contact Forms

A lightweight contact form builder for personal sites, blogs, and fansites — a fixed set of field types, one shortcode, and a searchable submissions inbox with CSV/JSON export, without the drag-and-drop builder/CAPTCHA-everywhere scope of a full plugin like Contact Form 7 or WPForms.

## What this plugin does

- **Contact Forms → All Forms**: a list of every form (title, recipient email, field count, submission count, and its `[contact_form id="N"]` shortcode ready to copy).
- **Contact Forms → Add New**: create or edit a form — a title, recipient email (defaults to the site's admin email), success message, optional redirect URL, and a field editor. Fields are added one row at a time from a fixed list — Name, Email, Subject, Message, Text, Textarea, Checkbox, Select, File Upload — each with a label and a required/optional choice (Select also takes a comma-separated list of options). A File Upload field accepts a single attachment up to 5MB, restricted to a small set of common file types (images, PDF, Word documents, plain text, Zip). Add/Remove/Move Up/Move Down are plain buttons, no drag-and-drop; without JavaScript the same rows still submit correctly.
- **Contact Forms → Submissions**: every submission across every form (or filtered to one), with All/Inbox/Spam/Archived status tabs, a search box, a date range filter, mark as read/unread, archive/unarchive, delete, and CSV/JSON export of the current filtered view. A File Upload field's value appears as a download link, streaming the attachment back through the admin — nothing a submitter uploads is ever web-accessible directly.
- The notification email sent for a new submission sets its Reply-To to the submitter's own address (from that form's Email field, when it has one), so replying from your inbox goes straight back to them.
- Every new, non-spam message also adds a **Contact form message** notification to each Administrator's Notifications inbox (with the unread count in the sidebar and an **Open inbox** button), so a message is noticed even when the email never arrives or lands in a spam folder. While that notice is unread, further messages only update its count ("3 unread contact form messages") instead of adding more, so a busy day or a bot cannot flood the inbox. Reading the notice starts a fresh group. Each Administrator can switch this off on My Profile.
- **Contact Forms → Settings**: optional Google reCAPTCHA and Cloudflare Turnstile keys, plus a switch to also check submissions against the site's existing Akismet configuration (Settings &rsaquo; Discussion) — all off by default.
- `[contact_form id="1"]` renders the form anywhere in post/page content.

## Notes

- Every submission is checked by a stack of spam protections before it's saved: a honeypot field and timing check that fail silently, a per-IP flood guard, and — if enabled — reCAPTCHA/Turnstile verification, followed by Akismet. reCAPTCHA/Turnstile are hard gates you explicitly opted into, so an unreachable verification service rejects the submission rather than letting it through; Akismet can only flag a submission as spam for review, matching its existing comment-moderation behavior. The Lumora Shield plugin's Contact Form Protection module adds a further content check on top of this stack — see that plugin's own README.

## Deleting this plugin

Deactivating or updating the plugin never removes anything. Deleting it removes its files, and keeps its data unless you tick **Also delete this plugin's data** on the confirmation screen. That erases, permanently: all forms, all submissions, uploaded attachments, notifications about new messages, and spam protection settings including CAPTCHA keys.

Back up first: activate Contact Forms and export CSV or JSON from Contact Forms › Submissions. That export doesn’t cover form definitions or uploaded attachments, so also make a database backup and copy the storage/contact-form-uploads folder.

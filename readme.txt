=== Custom Form RZR Application ===
Contributors: crownimmigration
Tags: visa, applications, razorpay, forms
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPLv2 or later

Build a configurable visa application form with required Razorpay checkout, application tracking, and an admin application queue.

== Installation ==

1. Copy the custom-form-rzr-application folder into wp-content/plugins/.
2. Activate Custom Form RZR Application in WordPress.
3. Open Visa Applications > Form and Payments. Set the base fee/currency and enter Razorpay test credentials. To price by dropdown choice, add one `Option = amount` line in that dropdown's price override box for each choice with a different price.
4. Create two pages and add [custom_form_rzr_application] and [custom_form_rzr_status], respectively.
5. Test a complete application using Razorpay test mode before switching to live keys and live mode.

== Features ==

* Add, remove, reorder, and configure required text, long text, email, phone, number, date, dropdown, checkbox, and file-upload fields.
* Default name fields are separated into first name and last name.
* Phone fields accept digits only and let administrators set a maximum of 6–25 digits.
* Collect and verify payment through Razorpay before creating the application.
* Set separate Razorpay test and live key pairs. The application fee is configured in the WordPress admin.
* Optionally redirect applicants to same-site pages after successful payment or payment failure/cancellation.
* Optionally set total application prices for dropdown choices; choices without an override use the base fee. Only one dropdown can control pricing.
* Send the applicant an application ID and submitted details by email.
* Generate new application IDs sequentially in the format AP00001.
* Review applications and update status in Visa Applications > Applications.
* Let applicants check status using their application ID or passport number.
* Show approved application details for download as a PDF.
* Store uploaded PDF/JPG/PNG files outside the WordPress web root when possible; administrators can download them from the application detail page.

== Notes ==

* The form requires exactly one email field. For passport-number lookup, include “passport” in a field label or name.
* Uploads are limited to PDF, JPG, and PNG, up to 10 MB per file.
* Keep WordPress, TLS, backups, and access to administrator accounts secure. If the plugin must store documents in the uploads directory because the parent of the WordPress root is not writable, it denies direct access with Apache/IIS rules; verify equivalent access restrictions with Nginx or custom web-server configurations.
* Email delivery depends on the WordPress mail configuration. Configure a reliable SMTP service on the site.
* Payment redirect URLs are optional and must point to pages on the same site.

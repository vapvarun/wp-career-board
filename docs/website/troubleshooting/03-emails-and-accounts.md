# Troubleshooting: emails and accounts

Find your symptom below. Each entry gives the cause and the fix.

## Career Board emails are not arriving

Work down this list:

1. **Is the email switched on?** Each email has an **Enabled** switch under **Career Board > Settings > Emails**.
2. **Is it in the log?** The **Email activity log** on the Emails tab lists each send with its template, recipient and status (Sent, Failed, Sent (test), Failed (test)). A Sent row means WordPress handed the message to your mail system, so the problem is delivery. A Failed row means `wp_mail()` refused it. Use **Send test** on a template to check.
3. **Is delivery set up?** Install an SMTP plugin and connect a sending service. WordPress's default mail function is often rejected or filed as spam.
4. **Is the sender right?** Check **From Name** and **From Email** in the **Sender** card. Use an address on your own domain.
5. **Did the member opt out?** Two emails are optional: the application deadline reminder for candidates and the job ending soon email for employers. Members turn them off under **Settings > Email Notifications** in their dashboard. Emails about accounts, applications and payments always send.
6. **Was the row removed?** Log rows older than **Keep Email History (days)** under **Settings > Advanced** are deleted automatically. The default is 180 days.

## A new member did not get a welcome email

**Cause.** The Welcome email is not sent while **Email Verification** is on, because the confirmation email goes first and serves as the welcome.

**Fix.** Nothing is wrong. To send the welcome email, turn Email Verification off under **Settings > Sign-ups**.

## A new member cannot sign in

**Symptom.** Sign-in says "Please confirm your email address first."

**Cause.** **Email Verification** is on and the member has not opened the link in the confirmation email. The email may be in spam, or the link expired.

**Fix.** The sign-in message and the expired-link page both offer **Send me a new link**. A new link can be requested about once a minute. If the confirmation email never arrives, work through "Career Board emails are not arriving" above.

## A new member confirmed their email but still cannot sign in

**Symptom.** After signing up or opening the confirmation link, the member reads "Your account is awaiting administrator approval."

**Cause.** Another plugin holds the account back. The usual one is BuddyNext with registration set to admin approval.

**Fix.** Approve the member in BuddyNext. It emails them when you do.

## The confirmation link opened the sign-in page

**Symptom.** A member opened the confirmation link and landed on the sign-in page, not their dashboard.

**Cause.** The link signs the member in only on the browser they signed up in. Opened anywhere else (another browser, a phone, a mail app), it confirms the address and shows "Your email address is confirmed. Sign in to continue." This stops anyone who gets hold of the link from signing in as that member.

**Fix.** Nothing is wrong. The member signs in with their password.

## A guest did not get status emails

**Cause.** Guests are emailed only if they gave an email address when applying. The employer dashboard says so when this is the case: "This applicant left no email address, so they were not notified."

## The mobile app cannot sign in with a password

**Cause.** WP Career Board Pro is not active or its licence is not valid (the app needs both, and **Settings > Mobile App** says so at the top), **App Password Sign-In** was turned off under **Settings > Mobile App**, the site is not on HTTPS, or the member is an administrator or editor or uses two-factor authentication (they are sent to the website instead). The app shows which one: it names Pro or the licence when that is the cause.

**Fix.** Activate Pro and its licence under **Settings > License**, or turn **App Password Sign-In** on under **Settings > Mobile App**. Members can also use the app's **Connect with WordPress** option, which sends them to your normal login page and needs no setting.

## A member asked to delete their account by mistake

**Fix.** The account is paused, not yet deleted, for 7 days (the site can change the wait). The member can choose **Cancel deletion** at the top of their dashboard, in **Account Settings**, in the app's Settings, or from the link in the email we sent them. You can also cancel it for them with **Keep account** under **Settings > Privacy > Pending account deletions**. Each of these sends an "Account Deletion Cancelled" email.

## A member cannot change their email

**Cause.** Changing the email needs the member's **Current password**. Without it the save is refused.

## The sign-up form says registration is closed

**Cause.** WordPress's **Anyone can register** setting under **Settings > General** is off, so the sign-up forms show a "registration closed" notice. **Open Sign-Up** under **Career Board > Settings > Sign-ups** shows the current state of that setting.

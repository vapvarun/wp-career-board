# Settings

You can set how jobs are reviewed and listed, who can sign up, how emails look and which pages hold each feature. Open **Career Board → Settings** in wp-admin. The sidebar groups tabs by the job you came to do, and each tab saves on its own with its own **Save changes** button. Saving keeps you on the same tab. The **Help** group at the bottom of the sidebar has a **Documentation** link that opens these docs in a new tab.

The defaults below are what a fresh install uses. A few defaults are safer on sites created from 1.8.0 on; those are marked "new sites". Sites that existed before 1.8.0 keep their settings and see one notice listing the safer defaults.

## Jobs & applications

| Tab | What it controls |
|---|---|
| **Jobs** | Review, listing length, order, salary currency, featured duration, Google for Jobs and sharing |
| **Applications** | Resume rules and withdrawing |
| **Industries** | The industries offered on company profiles, registration and the company directory filter |
| **Import** | Migrate from WP Job Manager. See [Import & Migration](./18-import.md) |

WP Career Board Pro adds more tabs to this group (Boards, Field Builder and Job Feed). Read them in the Pro documentation.

### Jobs

| Setting | Default | Description |
|---|---|---|
| **Auto-Publish Jobs** | Off | On: submitted jobs go live at once. Off: new jobs wait as Pending until approved under Career Board → Jobs |
| **Hide a job after this many reports** | 3 | When this many members with standing report a job, it is taken off the site as Pending until you review it under Jobs → Flagged. 0 turns auto-hide off (0-50). See [Moderation](./03-moderation.md#reported-jobs-flagged) |
| **Default listing length (days)** | 30 | The default job length, and the latest deadline an employer can pick: employers may shorten it but not extend it. A job saved in the admin editor with a blank deadline gets this length (tick **No expiry** there for an evergreen job). A board's own listing length, if set, wins. At its deadline a job stops taking applications and leaves listings, feeds and the sitemap within the hour. Its page stays up as an expired page (noindex, similar open jobs) so shared links keep working, and employers reopen it with a new deadline. There is no switch for this on sites created from 1.8.0 on. On sites created before 1.8.0 that had it off, past-deadline jobs keep listing until you click **End jobs at their deadline**, a button shown under this field only while the setting is off. Only jobs that ended in the last 7 days email their employer, so switching on does not email a backlog |
| **Jobs Per Page** | 12 | Jobs per page in the job listings block (1-100). 12 fills the 2, 3 and 4 column grids evenly; sites that already saved a value keep it |
| **Default order** | Newest first | How job lists are ordered before a visitor picks a sort: Newest first, Closing soonest, Highest salary, or Oldest first. Newest first lists featured jobs at the top. A keyword search always shows the best matches first |
| **Default Salary Currency** | USD | Pre-selected on the job form; employers can pick another per job |
| **Featured Duration (days)** | 30 | How long a job stays featured before it reverts (1-365). See [Featured Listing Expiry](./08-featured-expiry.md) |

To change how a single job is saved from wp-admin (deadline, **No expiry**, **Apply URL**, **Apply Email**), see [Edit a job in wp-admin](./20-edit-a-job-in-admin.md). To order and nest the category, type, location and experience lists, see [Categories, types, locations and experience levels](./19-job-terms.md).

The **Search engines and sharing** card on the same tab holds three more settings. They are covered in [Google for Jobs and Social Sharing](./17-google-for-jobs.md): **Google for Jobs** (on), **Default country** (your site language's country) and **Social sharing tags** (on).

### Applications

| Setting | Default | Description |
|---|---|---|
| **Resume Required** | On | Applicants must attach a resume. Turn off where a cover letter is enough |
| **Application Resume File Size (MB)** | 5 | Largest resume file an applicant can upload (1-20). PDF, DOC and DOCX only |
| **Allow Withdraw** | On | Candidates can withdraw their own applications until an outcome. The application stays in the employer's list as Withdrawn |

## Candidates & employers

| Tab | What it controls |
|---|---|
| **Sign-ups** | Open sign-up status, email confirmation, candidate role, login to apply |
| **Privacy** | Pending account deletions and the personal-data request log |

WP Career Board Pro adds Resumes and Credits tabs here. Read them in the Pro documentation.

### Sign-ups

| Setting | Default | Description |
|---|---|---|
| **Open Sign-Up** | Read-only | Shows whether visitors can create accounts. It mirrors WordPress's **Anyone can register** setting under **Settings → General**. When off, the sign-up forms show a "registration closed" notice |
| **Email Verification** | Off; on for new sites | New accounts stay signed out until they open the link in the "Confirm Your Email" email. On a BuddyNext community they are also not listed as members, and get no BuddyNext welcome, until then. If BuddyNext (1.3.5 or later) also verifies emails, members get one confirmation email, from BuddyNext, and it counts for both. If BuddyNext approves new members, accounts from the Career Board forms wait for that approval too. While a new employer waits, their company is a draft; it goes public when they are let in. If that email is switched off under Emails, sign-ups are not held |
| **Require Candidate Role** | Off | Off lets any signed-in member apply and keep a resume. On reserves the candidate experience for users with the Candidate role |
| **Require login to apply** | Off | On: only signed-in members can apply and the job page shows **Sign in to apply**. Off: visitors can apply with a name and email. Guest applications are limited to 10 an hour from one connection |

Sign-ups from one connection are limited to 5 an hour. Developers can change that with the `wcb_registration_rate_limit` filter.

### Privacy

The **Privacy** tab shows two lists:

- **Pending account deletions** - members whose account is paused for deletion, with the date the deleting starts and a **Keep account** button to cancel it for them. The wait is 7 days by default (`wcb_account_delete_wait`).
- **Privacy request log** - every personal-data export and erase request the plugin processed, and every deleted account, kept as evidence. Requests from people with no account show as **Guest (no account)**. Visitor IP addresses are stored only as a one-way hash.

See [GDPR & Privacy](./04-gdpr.md).

## Emails & app

| Tab | What it controls |
|---|---|
| **Brand** | One colour and one logo used by every Career Board email and the mobile app. The installable app (PWA) uses the colour, and its icon comes from your Site Icon under Settings > General. Your website itself follows your theme |
| **Emails** | Sender, footer text, and each email's on/off switch, subject and body. See [Email Notifications](./02-email-notifications.md) |
| **Mobile App** | Sign-in background, dark mode, legal links and password sign-in for the companion app |

**Brand.** **Brand Colour** (default `#4F46E5`) paints the email header, app buttons and the browser bar of the installable app. Pick a colour white text reads well on. **Logo** comes from the Media Library; a wide image around 400 x 120 px works best. On sites that existed before 1.8.0 the Brand starts as your old email header colour and logo, so emails look the same.

**Emails.** The **Sender** card at the top holds **From Name** (site name), **From Email** (site admin email) and **Admin Notification Email** (site admin email). Below it, the **Email look** card holds the footer text and the **Email templates** list holds one row per email.

**Mobile App.** The app needs WP Career Board Pro with a valid licence. Without them, a notice at the top of this tab says so, and the app cannot connect even when **App Password Sign-In** is on. Its colour and logo come from **Brand**. This tab sets:

| Setting | Default | Description |
|---|---|---|
| **Sign-in background URL** | Empty | Image behind the app's sign-in screen |
| **Dark mode** | Off | Open the app in dark mode by default |
| **Terms of service URL**, **EULA URL**, **Community guidelines URL** | Empty | App stores require published terms. A blank link is sent as empty, not as a placeholder |
| **Abuse contact email** | Empty | Public. Members email it about abuse. Blank shows your privacy page instead |
| **App Password Sign-In** | On | Lets members type their website password in the app. Administrators and editors, and members with two-factor authentication (BuddyNext, Two Factor, Wordfence Login Security, WP 2FA, Solid Security, AIOS or Shield; for any other two-factor plugin use the `wcb_app_password_requires_interactive` filter or turn this off), are sent to your normal login page instead. Turn it off if you do not run the app; the app's "Connect with WordPress" option then signs members in through your normal login page |

### Minimum age for the mobile app: 16

The app is for people aged 16 or older. The first time it opens, it asks the phone for an age range, or asks for a month and year of birth. Anyone younger cannot use the app. The rule is the same for every site, and there is no setting for it. The app does not send the date of birth to your site.

Your website has no such limit, so younger candidates can keep using it in a browser. Tell them this if you offer first jobs or student jobs.

## Site

| Tab | What it controls |
|---|---|
| **Pages** | Assigns the WordPress pages that hold each Career Board block |
| **Integrations** | Install and activate other Wbcom plugins that work with Career Board |
| **Advanced** | Content width, email history retention, Visitor IP address, Remove Data on Delete |

WP Career Board Pro adds AI Settings, Analytics, Job Alerts and License tabs here. Read them in the Pro documentation.

### Pages

You can choose which WordPress page holds each feature. If the Setup Wizard ran, these are filled in for you. If a page is missing, a banner names it, and **Create Missing Pages** creates only what is missing: it keeps pages you already have and adopts a page that already contains the right block, so it never makes a duplicate.

| Setting | Slug | Purpose |
|---|---|---|
| **Jobs Archive Page** | `/find-jobs/` | The main job board browse page |
| **Employer Dashboard Page** | `/employer-dashboard/` | The employer's management page |
| **Candidate Dashboard Page** | `/candidate-dashboard/` | The candidate's tracking page |
| **Company Directory Page** | `/find-companies/` | The public company directory |
| **Post a Job Page** | `/post-a-job/` | The standalone job-submission page |
| **Employer Registration Page** | `/employer-registration/` | The sign-up page for both employers and candidates |
| **Find Candidates Page** (Pro) | `/find-candidates/` | The candidate directory. An older `/find-resumes/` page still works |
| **Job Map Page** (Pro) | `/job-map/` | Jobs plotted on a map with a radius filter |

The browse pages use `/find-jobs/` and `/find-companies/` because `/jobs/` and `/companies/` belong to the job and company archives.

If a page is not assigned, links that depend on it, such as "View your dashboard" in emails, fall back to the home page. Always fill these in.

### Anti-spam

A hidden honeypot field protects every submission form automatically, with nothing to set up. Career Board does not include a CAPTCHA. If your site needs one, add a CAPTCHA or spam-filter plugin that hooks `wcb_pre_job_submit`, `wcb_pre_application_submit` and `wcb_pre_registration`.

### Advanced

| Setting | Default | Description |
|---|---|---|
| **Content Width (px)** | 0 (follow your theme) | How wide Career Board pages run. Leave at 0 to follow your theme. Otherwise 720 to 1920: a smaller number is raised to 720, a larger one lowered to 1920 |
| **Keep Email History (days)** | 180 | How long the email log and notification history are kept before a daily task deletes them. 0 keeps them forever (0-3650) |
| **Visitor IP address** | Direct connection | Which header carries the real visitor address when your site runs behind a proxy. Details below the table |
| **Remove Data on Delete** | Off | Off keeps your data when you delete the plugin, so a reinstall picks up where you left off. On: deleting Free (or Pro) erases jobs, applications, companies, resumes, uploaded resume files, credit balances, settings and roles. It cannot be undone. Deactivating never deletes anything. The WordPress pages the plugin created are not deleted either |

**Visitor IP address.** Sign-ups, guest applications and app sign-ins are limited per visitor IP address (an IPv6 visitor counts as one address per /64). If your site runs behind Cloudflare, a load balancer or another proxy, every visitor reaches WordPress from the proxy's address, so choose your proxy here: Cloudflare (CF-Connecting-IP), a load balancer or proxy (X-Forwarded-For) or an Nginx proxy (X-Real-IP). Leave it on **Direct connection** otherwise, because anyone can send these headers. Behind two layers, such as a CDN in front of a load balancer, choose the CDN's own header (Cloudflare for CF-Connecting-IP); X-Forwarded-For would read the CDN's address and every visitor would share one limit. A CDN without its own header needs X-Forwarded-For plus the `wcb_client_ip_trusted_hops` filter set to 2.

## Saving settings

Click **Save changes** at the bottom of a tab. Each tab saves separately and saving one tab never changes another.

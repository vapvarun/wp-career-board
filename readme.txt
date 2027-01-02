=== WP Career Board ===
Contributors: wbcomdesigns
Tags: job board, jobs, employment, career, gutenberg
Requires at least: 6.9
Tested up to: 7.2
Stable tag: 1.9.4
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A complete job board for WordPress - built on Gutenberg blocks and the WordPress Interactivity API.

== Description ==

WP Career Board is a full-featured job board plugin built on Gutenberg blocks and the WordPress Interactivity API. Employer dashboards, candidate applications, company profiles, BuddyPress integration, and full applicant tracking - free. Included with Reign Theme.

WP Career Board is fully functional as a free plugin. [Pro](https://wbcomdesigns.com/downloads/wp-career-board-pro/) extends it with advanced hiring tools, monetisation, and automation.

== Pro Features ==

[WP Career Board Pro](https://wbcomdesigns.com/downloads/wp-career-board-pro/) adds:

* **Application Pipeline** - Drag-and-drop Kanban board with custom hiring stages per job
* **Resume Builder** - Rich candidate resume profiles with education, experience, and skills
* **Credits System** - Sell job posting credits to employers via Stripe
* **AI Job Descriptions** - Auto-generate compelling job posts with AI
* **Multi-Board Engine** - Run multiple independent job boards from a single install
* **Custom Field Builder** - Add custom fields to jobs, applications, and company profiles
* **Job Alerts** - Candidates receive email alerts for new matching jobs
* **Job Feed** - Publish jobs as RSS/XML feeds for aggregators
* **Maps Integration** - Display job locations on an interactive map
* **Priority Support** - Direct support from the Wbcom Designs team

== Installation ==

1. Upload the plugin zip via Plugins → Add New → Upload Plugin.
2. Activate the plugin.
3. Go to Career Board → Settings and run the Setup Wizard to create all required pages.

== Frequently Asked Questions ==

= Does this plugin require WooCommerce? =
No. WP Career Board is a standalone job board - no e-commerce plugin is needed.

= Can candidates apply without creating an account? =
Yes. Guest applications are supported out of the box with name, email, and cover letter fields. If the email already belongs to an account, the visitor is asked to sign in to apply, so the application lands on that account.

= Does it work with block themes? =
Yes. All frontend UI uses Gutenberg blocks with the WordPress Interactivity API, compatible with both classic and block themes.

= How do I migrate from WP Job Manager? =
Go to Career Board → Settings → Import and use the built-in migration tool. It runs in batches and can be run again safely. Your original WPJM data is never modified.

== Screenshots ==

1. Homepage with hero search, featured jobs, and industry categories.
2. Find Jobs page with keyword search, type filters, and grid/list toggle.
3. Single job page with apply panel, company sidebar, and share buttons.
4. Employer dashboard with job stats, recent applications, and active jobs.
5. Candidate dashboard with applications tracker and saved jobs.
6. Admin settings with tabbed configuration panels.

== Changelog ==

= 1.9.4 - January 2027 =

* Improve  - In the editor, Job Listings, Featured Jobs, Recent Jobs, Job Stats, Job Search Hero and Company Archive show the real block instead of a grey box.
* Improve  - An employer without a company sees a reminder with a link on the dashboard and on both job forms. Posting stays open.
* Improve  - The Job Single and Company Profile blocks let you choose the job or company, and show it in the editor. On a normal page they used to stay empty.
* Improve  - Moving a job, company or application to the Trash shows a message with Undo.
* Improve  - Removing the sample data first says how many real applications are on sample jobs.
* Improve  - An employer who opens the candidate dashboard gets a link to the employer dashboard.
* Improve  - Job, company and resume texts stop at 900 pixels, so they stay easy to read on a wide theme.
* Fix      - A person with the Editor role can choose a job board in the Job Listings block; the list only had "All boards".
* Fix      - Company logos in Recent Jobs are large enough to recognise. They were 14 pixels wide.
* Fix      - Employers who sign in at wp-login.php land on their dashboard instead of the WordPress profile page.
* Fix      - View in Dashboard in the new application email opens that job's applications.
* Fix      - A mistyped Apply Email in the job editor keeps the previous address and says so, instead of emptying it.
* Fix      - A past application deadline gets a message that says which dates can be chosen.
* Fix      - The job forms say a job can be reopened after it ends; they no longer mention a Renew action.
* Fix      - Without Pro, the Delete my account text no longer mentions resumes or job alerts.
* Fix      - The Hired and Rejected messages no longer say the choice cannot be undone.
* Fix      - The guest apply form has even space between its fields.
* Fix      - Removing sample data counts the sample accounts, and the button no longer stays on Removing.
* Fix      - The note beside a private resume names everyone who can open it.
* Fix      - Employers who use the theme's Login link on the home page land on their dashboard too.
* Fix      - The single-page job form shows the Apply Email message at the field as soon as you leave it.
* Fix      - Job Stats counts people with a public resume, the same ones a visitor can find.
* Fix      - An AI assistant can no longer delete the Remote and Other locations, and both keep their slug.
* Fix      - The application screen no longer offers Add New Application, which made an application without a job.
* Fix      - Right-to-left: the arrow of the lists in the job search no longer covers the text.
* Fix      - On BuddyX Pro, Career Board pages follow the theme's Max Content Layout Width and line up with the header and your other pages.
* Fix      - A job posted by a co-owner who has no company of their own belongs to the company they co-own. It had no company, and the other owners did not see it.
* Fix      - A rejected job or a saved draft sent for review emails the site owner, as a new job does.
* Dev      - New action `wcb_job_sent_for_review`: an existing job goes to review.
* Dev      - Removing the sample data also removes sample resumes and counts them under `resumes`.
* Compat   - Released together with WP Career Board Pro 1.9.4.

= 1.9.3 - December 2026 =

* Improve  - Settings > Mobile App says when the app needs Pro or an active license, and app sign-in names that reason.
* Fix      - Without Pro, the candidate and employer dashboards and the sign-up message no longer mention resumes or job alerts.
* Fix      - Apply Email shows its message at once for an address with a mistake in the domain, such as two dots.
* Fix      - The Remote and Other locations can no longer be deleted; before, they came back and their jobs lost the location.
* Fix      - Account deletion keeps shared companies, scheduled jobs and reported jobs in the right state on large accounts.
* Fix      - When a saved resume cannot be attached to an application, the message says what to do on the website and in the app.
* Compat   - Released together with WP Career Board Pro 1.9.3.

= 1.9.2 - December 2026 =

* Fix      - The mobile app's email and password sign-in is on by default like the other apps; a site that turned App Password Sign-In off stays off, administrators, editors and members with two-factor authentication are sent to the website, the route closes when the app is off, and a login core would rewrite (entities, padding) or over 100 characters is refused before any lookup.
* Fix      - The mobile app shows its email and password form only when password sign-in is on, the app is on and the site is on https, so it no longer offers a form that always fails.
* Security - An app key can no longer be turned into a website login, which would skip the second sign-in step.
* Compat   - Released together with WP Career Board Pro 1.9.2. Install both updates together.

= 1.9.1 - December 2026 =

Safer account deletion with 7 days to cancel, and fixes for employers and the mobile app.

* New      - Members can report another member from the mobile app.
* Improve  - My Applications in the mobile app shows the company logo, and the app shows your site logo when no job board logo is set.
* Improve  - German, Spanish, French, Korean and Dutch: about 300 texts that showed in English are translated.
* Fix      - Delete my account now asks you to confirm with your password, pauses and hides the account, its applications included, for 7 days so you can cancel, then deletes everything you posted with it; payment and credit records are kept without your name, and posts or pages you wrote for the site pass to the site administrator.
* Fix      - Delete my account shows what goes first, then asks for your password and starts the 7-day wait at once; "I don't know my password" emails a confirmation link instead, and there is no word to type; cancelling sends one email saying so.
* Fix      - Delete my account: a wrong password is said right under the password field; on a phone the message was below the screen.
* Fix      - While an account waits to be deleted it gets no emails or notifications except the ones about the deletion, its Cancel link opens a page with a Cancel button (the wp-admin profile when no dashboard page is set, never the home page), and a deletion from the Users screen also deletes the member's own uploads instead of passing them to the administrator.
* Fix      - While an account waits to be deleted, both dashboards show the date and a Cancel deletion button at the top of every screen.
* Fix      - A company that a colleague also runs stays online when its creator deletes their account, and passes to that colleague. It went offline.
* Fix      - The mobile app in a web browser can save and re-read on a site without BuddyNext; the site now allows its request headers across origins.
* Fix      - Applications list: the "new" dot sits beside the name, also on phones, and a screen reader says the status with the name.
* Fix      - On phones, a dashboard section title no longer touches the link beside it.
* Fix      - With BuddyX and BuddyX Pro, the selected filter, tab or switch in the dashboards and the job editor is highlighted again.
* Fix      - Featured Jobs block: clearing the section title shows no title.
* Fix      - With BuddyNext active, job pages use the community's color when it differs from the theme's.
* Fix      - Emails and notices about a job go to the employer who runs the company, also when an administrator created the company or the job. They went to the administrator.
* Fix      - Choosing an Application Deadline on a job saved with No expiry unticks No expiry and keeps the date. The date was dropped on save.
* Fix      - Applications from before 1.9.0 show the applicant's and the job's names in their title, not their numbers.
* Fix      - A scheduled job, company page or resume no longer goes live while its owner is suspended or waits to be deleted. It is scheduled again when they return.
* Fix      - A scheduled job is listed again: under Career Board > Jobs with its own Scheduled filter, and in the employer's My Jobs with the date it goes live.
* Fix      - After posting on a paid board, the line about the credits it will take goes away. It read like a second charge.
* Fix      - The multi-step job form says a wrong apply email right under the field, not at the last step.
* Fix      - The join form names the privacy policy only when the site has published one. The link reopened the same page.
* Fix      - Pending Review on the Career Board dashboard opens the pending jobs.
* Fix      - The Category field and the Jobs filter button are left out while there is nothing to choose from, and a saved job with no type shows no empty badge.
* Fix      - Application titles show "&" and "<" as typed on the edit screen.
* Fix      - Status badges in the admin are easier to read.
* Fix      - Removing both plugins with "remove data" on, then installing them again, no longer makes a later removal of Pro erase its data when the setting says keep.
* Security - The license library no longer stores the license holder's name and email, and removes them where an older version stored them.
* Dev      - REST API: an application carries `company_logo`, and a job carries the viewer's own `application_id`.
* Dev      - REST API and abilities: job lists take the status `scheduled`, and a scheduled job reports it.
* Compat   - Released together with WP Career Board Pro 1.9.1. Install both updates together.

= 1.9.0 - December 2026 =

* New      - AI tools can do what an administrator does in the Jobs, Companies, Applications, Employers and Candidates lists: find by status, create a company, manage co-owners, export, trash, restore, suspend and dismiss reports.
* New      - AI tools can add, rename, reorder and delete categories, job types, locations, experience levels, tags and company industries, for an administrator.
* New      - AI tools can read the email log, preview and test emails, read privacy requests, keep an account that waits for deletion, import from WP Job Manager and install companion plugins, for an administrator.
* New      - The Jobs list has an "Another company" view: jobs that name a company their employer does not run.
* Improve  - Lists for AI tools are short: 10 rows with the key facts, and a link to the admin screen with the rest.
* Improve  - Pending account deletions on the Privacy tab are listed soonest first.
* Improve  - The Featured Jobs block shows the company logo, job type and salary.
* Improve  - Sample data comes with six sample members who own the companies and apply for the jobs, each with a picture.
* Improve  - The Add-ons page lists the plugins on your site, what you can add, our themes and the Wbcom Collection, and installs a free plugin, the Wbcom Assistant included, in one click.
* Improve  - Setup steps read by the Wbcom Assistant and AI tools now link to the screen where each one is done.
* Improve  - A new Free vs Pro page shows what each edition does for you, and offers Activate when Pro is installed but not active.
* Improve  - Every settings screen has the same clear layout, with larger fields and buttons and a menu that fits a phone.
* Fix      - Saving a rejected, closed or expired job no longer says it is live. A rejected job can be resubmitted right there.
* Fix      - Job and company lists that load by filter or Load more, and in the app, show a closed job, a verified company, a new logo or a renamed location at once. They could be five minutes behind.
* Fix      - Searching applications by candidate name finds every match on large boards. It stopped at 500 people.
* Fix      - Job, company and resume titles keep words in < > when an administrator without the unfiltered HTML right saves them, as on multisite. Quick Edit shows such a title as typed.
* Fix      - A job given to another employer moves to that employer's company, so the old company can no longer edit it or read its applicants.
* Fix      - Applications with the same date keep one order, so no page repeats one or leaves one out, and the CSV export of a large board is faster.
* Fix      - An AI tool that sends a mistyped form field key for a job or resume gets an error instead of a success that saved nothing.
* Fix      - Text with a backslash, such as C:\temp or DOMAIN\user, is kept as typed in names, bios, cover letters, answers, notes, companies, jobs and imports. The backslashes were dropped.
* Fix      - A person's name with "&" reads as typed in the app, on the dashboards, in applications and in exports. It showed as code.
* Fix      - A mistyped email with a space or a stray character is refused when someone applies as a guest or signs up. It was changed into another address and accepted.
* Fix      - The status email sends a guest to the job page, not to a dashboard that needs an account.
* Fix      - New applications are titled with the applicant's and the job's names, not their numbers. Earlier applications keep their title.
* Fix      - Job Search Hero, Featured Jobs, Recent Jobs and Job Stats follow the page's content width on block themes, offer Wide and Full, and fit a narrow column.
* Fix      - After an import from WP Job Manager, a job without a company no longer shows the company of another job by the same author.
* Fix      - In right-to-left languages, the arrow in links such as "View all" points the right way.
* Fix      - Featured Jobs has space above "View all jobs".
* Fix      - Editing an imported job keeps the company name it has, and a job imported without a company stays without one until someone picks it.
* Security - An import from WP Job Manager only gives an author the company their own jobs created, not one that someone else runs. A job that names another employer's company shows the name without joining that company.
* Dev      - GET /wcb/v1/applications lists applications across all jobs for administrators, and /jobs and /companies take a status.
* Dev      - Filter wcb_member_row changes a member in the list-members result.
* Dev      - Filter wcb_trash_types adds a post type to what the abilities can trash, restore and delete.

= 1.8.7 - December 2026 =

* New      - AI tools can read and run the job board for an administrator: jobs, companies, applications, settings, setup and demo content. Works with the MCP Adapter plugin.
* New      - WP-CLI commands wp wcb demo seed, status and remove.
* New      - The mobile app can filter applications by status and load saved jobs page by page.
* New      - A private BuddyNext community also hides jobs, companies and resumes from visitors who are not signed in. To keep the board public, return false from the wcb_require_login_for_content filter. Needs BuddyNext 1.3.5.
* New      - Employers get an email when a job's closing date passes before it goes live, with a switch under Emails.
* New      - Both job forms suggest the site's existing tags while an employer types, most used first.
* Improve  - The withdraw dialog now says you can apply again while the job is open.
* Improve  - The new job alert form says where matching jobs will reach you.
* Improve  - The app sign-in shows the site's logo and colour, and names the phone in Application Passwords.
* Improve  - Company, applicant, saved candidate and blocked member lists, and the Recent Jobs and Similar Companies blocks, load with far fewer database queries.
* Fix      - The mobile app lists experience levels by seniority, and job types, categories and locations in the order you set, as the website does.
* Fix      - A new account that has not confirmed its email is no longer listed or welcomed as a BuddyNext member, and confirming once is enough for both plugins.
* Fix      - Accounts from the sign-up forms wait for approval when BuddyNext approves new members, instead of being signed in and welcomed. Needs BuddyNext 1.3.5.
* Fix      - A new employer's company page is not public until they have confirmed their email or been approved.
* Fix      - New members get one confirmation email, not two, when BuddyNext verifies emails too. Needs BuddyNext 1.3.5.
* Fix      - An email confirmation link no longer confirms an address the account was changed to after the link was sent.
* Fix      - Switching an email off no longer removes the notice from the BuddyNext notifications.
* Fix      - The applications CSV names the timezone in the Submitted heading, e.g. "Submitted (Asia/Kolkata)", and its file name uses the site's time.
* Fix      - Closed and expired jobs can be opened in the mobile app, marked as no longer taking applications.
* Fix      - Signing in to the mobile app before confirming your email now says so.
* Fix      - A wrong number, email or date in a custom field is refused with the question named, instead of being saved empty.
* Fix      - When an application is refused, the job page shows and reads out the reason instead of leaving it above the screen.
* Fix      - A job linked to a company shows that company's name in lists, feeds and the mobile app, as the job page does.
* Fix      - Saved jobs in the mobile app show the company logo and whether you applied.
* Fix      - An account whose deletion date has passed is deleted on time, even when many others wait for a later date. A cancellation made while the job runs is respected.
* Fix      - Blocking an employer also hides their companies, and their jobs in Saved, Recent, Featured and Similar jobs. Saves return after an unblock.
* Fix      - A block in BuddyNext also hides that member's jobs, companies and resumes, and a block in the mobile app can be shared back. Needs a BuddyNext Pro version with this support.
* Fix      - A company with a formatted description no longer shows its code in the mobile app.
* Fix      - A job whose closing date has passed can no longer be approved, which put it live already closed. The bulk action names the jobs it left out.
* Fix      - My Jobs says why an approved job still waits when its closing date has passed.
* Fix      - A notice about an application names its job, and opens the job when no dashboard page is set.
* Fix      - My Applications shows "Job removed" while a job is in the trash, no longer links to a page that is not there, and brings the earlier status back if the job returns.
* Fix      - Long job titles in My Applications wrap to two lines on phones instead of running past the card.
* Fix      - Job archives no longer give search engines a "next page" link to a page that does not exist, and use the Jobs per page setting for their page count.
* Fix      - Selected text in the description editor is readable in dark mode.
* Fix      - Selected text in the description editor stays readable with any theme color, and so does the #OpenToWork badge on BuddyX.
* Fix      - A date that is only a year or a month shows as it was typed, never as today's date.
* Fix      - The withdrawal email names the candidate and the job in its subject and opens that job's applications.
* Fix      - The WP Job Manager import screen says what is not copied, instead of promising that nothing is lost.
* Fix      - Resumes imported from WP Job Manager bring their photo and resume file. Run the import again for resumes imported earlier.
* Fix      - The job list and employer dashboard no longer log errors in the browser console when SCRIPT_DEBUG is on.
* Fix      - The Saved resumes badge on the employer dashboard counts only the resumes the list shows.
* Fix      - Saving a job alert with one tap no longer changes how often an alert you already have is sent.
* Fix      - The Saved jobs, Saved companies and Saved resumes numbers in the employer dashboard go down when you remove one.
* Fix      - Installing another plugin with WP-CLI right after activating Career Board no longer stops without installing it.
* Fix      - A job tag such as C++ or C# is saved as typed instead of as C, a number typed as a tag stays a tag, and editing a job shows tag names.
* Fix      - Job titles and company names with a < or > sign show as typed in job lists, dashboards, forms, email subjects and exports.
* Fix      - Job titles and company names keep a word typed in < >, and wp-admin shows them as typed.
* Fix      - Cover letters, bios, notes, custom field answers and company taglines keep a typed < or >, and the text between them.
* Fix      - The cover letter is shown as plain text in wp-admin.
* Fix      - Text in Career Board blocks is printed exactly as it was typed.
* Security - Erasing a person's data, or deleting their account, also covers applications in the Trash and the name in an application's address.
* Security - Job lists keep answers meant for employers or administrators out of the copy shared with visitors.
* Dev      - Permission checks go through WCB\Core\Access::can(). The plugin's wp_is_ability_granted() still works and is deprecated.
* Dev      - New filters wcb_abilities, wcb_ability_public, wcb_settings_catalog, wcb_demo_content, wcb_setup_steps and wcb_describe.
* Dev      - A single job or company in the REST API includes description_html, the description as its page shows it.
* Dev      - Jobs in the REST API include tag_names, and a single company includes is_bookmarked.
* Dev      - A community plugin can share its block list through the wcb_hidden_author_ids, wcb_blocked_member_ids and wcb_block_member_message filters.
* Dev      - The wcb_jobs_viewer_rows filter adds data for the person asking to a job list; rows changed through wcb_jobs_post_filter are shared by everyone.
* Dev      - Settings for the mobile app include the largest resume file, as apply_resume_max_mb.
* Dev      - POST /wcb/v1/jobs keeps the status draft or closed for people who approve jobs, instead of publishing. An employer who sends one gets a 403.
* Dev      - The status history in the REST API includes the note saved with each change, for employers and administrators.
* Dev      - The wcb_hold_page_url filter names the page where a member finishes account setup before seeing the job board.
* Dev      - New actions wcb_job_deadline_passed_in_review and wcb_resume_imported, and an application in the REST API includes resume_file_url.
* Dev      - New action wcb_job_payment_waived fires when a wcb_job_payment_exempt rule makes an action on a job free.
* Dev      - Titles, names and typed text in REST responses are plain text. Escape them before printing them as HTML. New WCB\Core\Text helpers: title(), line_to_save() and lines_to_save().
* Compat   - Aligned with WP Career Board Pro 1.8.7. Install both updates together.

= 1.8.6 - November 2026 =

Company co-owners, stronger candidate privacy and tighter permissions.

* New      - Company co-owners: the company's creator adds and removes co-owners from the employer dashboard, and admins from the company screen, REST or WP-CLI.
* New      - A Closed status tab on Applications holds withdrawn, position-closed and job-removed applications, so the tabs add up to All.
* Improve  - A withdrawn application tells the employer the candidate withdrew, instead of showing empty sections.
* Improve  - Marking an applicant Rejected or Hired asks first, since it emails the candidate.
* Improve  - Counting job views no longer writes a temporary database row and lock for every visitor, which keeps busy boards fast.
* Improve  - A page that needs Pro shows a styled notice with a Go to Plugins link for admins.
* Improve  - Eleven blocks have plain descriptions in the editor and block inserter.
* Improve  - The active Jobs or Companies switch on the candidate's Saved view is clearly marked.
* Improve  - The employer sees a notice when a candidate withdraws, and the candidate sees one when a job they applied to is removed.
* Fix      - Featured Jobs, Job Alert Card, Job Search Hero, Similar Companies, Recent Jobs and Job Stats can be selected in the editor again, so their settings open.
* Fix      - Publish, Resubmit and Reopen on My Jobs show the status the site stored, so a job waiting for review no longer reads Published.
* Fix      - On a board that needs approval the draft action reads Submit for review, and a job the site sent back to Draft says Returned by the site instead of Not submitted yet.
* Fix      - Multi-choice answers whose choices contain commas keep every ticked choice when the form is saved again.
* Fix      - The verified tick sits right after the company name on Find Companies.
* Fix      - The logo upload on a new company appears once the company is saved, instead of failing out of sight.
* Fix      - A new site starts with the default job types and experience levels, so the job form dropdowns are not empty.
* Fix      - Changing the status of a trashed application, from the API or WP-CLI, says it is in the trash instead of reporting no change.
* Fix      - A job waiting for review shows the day it was submitted, and a new pending job no longer reads 57 years old in the API.
* Fix      - The co-owner routes answer No company found for an ID that is not a company, and refuse to remove the company's creator with a clear message.
* Fix      - The Similar Companies block preview tells the site owner how to set it up.
* Fix      - My Jobs says when a waiting job's closing date has passed, so the employer knows to set a new date.
* Fix      - Sending one half of a pay or date range through the API no longer erases the other half, and a range whose end is before its start is refused.
* Fix      - A company's founded year must be a year from 1800 to this year.
* Fix      - The company edit screen says why a link, a founded year or a co-owner was not saved, instead of only Post updated.
* Security - A withdrawn application no longer gives the employer the candidate's CV, email, cover letter or answers, in the dashboard or the CSV export.
* Security - A trashed application can no longer be changed by the employer (status, notes, rating) or withdrawn, and no status email is sent.
* Security - Jobs, applications, companies, resumes and boards have their own capabilities, so Editors, Authors and Contributors can no longer write them through the WordPress REST API.
* Security - A withdrawn candidate's AI score, summary and fit reason are hidden from the employer, and the co-owner search no longer lists administrators.
* Dev      - New REST routes /employers/{id}/owners (GET, POST), /employers/{id}/owners/{user_id} (DELETE) and /employers/{id}/owners/search, and the wp wcb company owners command.
* Dev      - Applicant lists accept status=closed.
* Dev      - wcb_moderation_status_changed fires for every job or resume a moderation hide or restore changes.
* Dev      - The test seed cleanup removes only what the seed created, and tests/run-all-tests.sh needs WCB_TESTS_DISPOSABLE_SITE=1.
* Dev      - The build compiles every file on the minimum PHP version (8.1), so syntax that needs a newer PHP cannot ship.
* Compat   - Aligned with WP Career Board Pro 1.8.6. Install both updates together.

= 1.8.5 - November 2026 =

A release for 1.8.4 that tightens CV privacy and speeds up large sites.

* New      - The Jobs list filters by category, job type and location.
* New      - A new board gets default job types and experience levels.
* New      - A resume made from an uploaded CV shows its file on the resume page, with Download CV for the candidate, the employer applied to and admins.
* Improve  - The Applications list has one toolbar row for status, filters, export and search.
* Improve  - Admin lists, dashboards and the job form show dates in the site's date format.
* Improve  - Applicant board cards, company badges and dashboard list rows look the same everywhere, and the board scrolls cleanly on a tablet.
* Improve  - A job form on a trashed board opens like an unscoped form, and a restored board comes back published.
* Fix      - View resume opens the resume sent with that application, not the candidate's latest one.
* Fix      - A remote job shows Remote once, and a second Remote place folds into the built-in one.
* Fix      - The job form preview shows Remote once when a remote job also has the Remote place picked.
* Fix      - The save heart on job and company cards tells screen readers whether the item is saved.
* Fix      - Every list route sends the standard X-WP-Total and X-WP-TotalPages headers, so apps and headless clients can page.
* Fix      - The status updated message in Applications stays with the applicant it was saved for.
* Fix      - Saved jobs and companies show as saved on every card, including cards from Load more and after a sort or filter change, and a heart can no longer remove a save.
* Fix      - A job list no longer repeats one lookup per job when the employer's company was deleted.
* Fix      - A job view counts once per visitor an hour, so reloading a page no longer inflates views.
* Fix      - Saving a job or company that does not exist, or is not live, is refused with a not found answer.
* Fix      - Custom field types show the same value on every screen, including File links and choices that contain commas.
* Fix      - A job form on a paid board shows Featured as included instead of offering it for sale.
* Fix      - The plugin's full-width template applies only to app pages, not to display blocks.
* Fix      - Alert auto-hide follows the hide itself, not the report count.
* Fix      - Job listing length is held to 1-365 days on every path.
* Fix      - Turning email verification off releases members still waiting on it.
* Fix      - A ?board= link stays applied in the job listings, and applicant names no longer collapse after ranking by AI fit.
* Fix      - Company initials match on the job page, company page and lists.
* Fix      - A company co-owner can list the company's applications, as they can for its jobs.
* Fix      - A job an admin features is marked Featured instead of reporting success and doing nothing.
* Fix      - A trashed application can no longer be read over the REST API except by an admin.
* Fix      - A candidate's profile over the REST API follows the resume access setting, and an employer the candidate applied to always sees it.
* Security - A trashed application no longer grants access to a private CV, and the access check runs one query.
* Security - A guest application counts against the hourly limit before its answers are read, and the multi-choice answer splitter is bounded.
* Security - A visitor's IP address is stored as a keyed hash.
* Security - The sign-up routes count a try for an address that already has an account, so checking which emails are registered is rate limited.
* Security - The app password limiter keys its counters with the site salt, and an IPv6 visitor counts as one address per /64.
* Dev      - Admin scripts use wp.apiFetch.
* Compat   - Aligned with WP Career Board Pro 1.8.5. Install both updates together.

= 1.8.4 - November 2026 =

A fix release for 1.8.3.

* New      - My Resumes rows show whether each resume is Public or Private.
* New      - The employer dashboard shows each job's views in the last 30 days, counting one view per visitor per day.
* New      - The Jobs list has an Applications column that links to that job's applications.
* Improve  - The application edit screen shows only the hiring status, without core's Publish, Slug, Discussion and Custom Fields boxes.
* Improve  - Site Health warns when the hourly job-expiry check is missing or overdue, for example when WP-Cron is off with no server cron.
* Improve  - My Jobs, the job list and the company page read job locations and types without a query per row.
* Improve  - The company archive and job listings load company logos in one query, so a page of 20 costs the same as a page of 3.
* Improve  - Open Graph and Twitter tags step aside when Yoast SEO, Rank Math, All in One SEO or SEOPress is active; the wcb_social_tags_enabled filter overrides it.
* Improve  - The setup wizard turns on visitor sign-up by default for a new install, and the sign-up page is titled Join.
* Improve  - Setting a job deadline in the past through the REST API is refused with a message, and an existing past deadline can stay unchanged.
* Improve  - The built-in CAPTCHA (Turnstile, reCAPTCHA) is removed; the honeypot stays, and a site that wants a CAPTCHA adds its own plugin on the wcb_pre_job_submit, wcb_pre_application_submit and wcb_pre_registration filters. Saved provider keys are deleted on upgrade, and app-config no longer lists a CAPTCHA.
* Improve  - A job with no location publishes like any other and the Jobs list marks the ones Google for Jobs will not list; the Require a location setting is removed.
* Fix      - The dashboard setup checklist counts the same pages as the Missing pages notice and the setup wizard.
* Fix      - The dashboard Employers count matches the Employers list, which shows people with the Employer role.
* Fix      - On multisite, candidate and employer sign-up follows the network registration setting, so subsites whose network closes registration refuse sign-up.
* Fix      - Logging out clears the unsent job form draft saved in the browser.
* Fix      - The job form's board list shows every board, not only the first 50, and Free-only sites no longer show a board picker.
* Fix      - A deadline typed past the board maximum is moved to the maximum with a notice, and the success screen shows the date that was saved.
* Fix      - The single-page job form says when a job is held for review, keeps that message on screen, no longer links to a page the employer cannot open, and shows no "stays live until" line for a pending job.
* Fix      - The job form's success panel spacing and alignment match the multi-step form.
* Fix      - My Jobs hides View for jobs that have no public page yet.
* Fix      - Custom field, company and candidate profile links keep only real web addresses, a bare domain is saved as https, the form shows an inline error, and invalid stored links no longer show as dead links.
* Fix      - Links in the job page's Additional details are underlined and use the link colour.
* Fix      - On right-to-left sites the job page and Post a Job no longer scroll sideways.
* Fix      - Plugin Check prepared-SQL findings in the Applications admin search.
* Fix      - A job whose Apply URL is not a real web address now shows on-site Apply instead of a dead link, in the job page, the REST API, the RSS feed, the job form and imports.
* Fix      - Searching Applications by job title also finds applications to expired, closed and draft jobs.
* Fix      - Deleting a job refreshes the job counts on the archive and company pages at once.
* Fix      - Approving a job from the Pending list removes its row, while approving from other lists keeps the row and updates its status.
* Fix      - Saved jobs that are expired or closed stay in the candidate's list and open their job page instead of a 404.
* Fix      - A remote job with no default country is left out of Google for Jobs data, and the Jobs list badge says how to fix it.
* Fix      - On multisite, the setup wizard no longer offers a sign-up toggle the network controls.
* Fix      - The job search hero keeps the sidebar filters already chosen when a keyword is submitted.
* Dev      - New \WCB\Core\Text::web_url(), BoardsModule::options_for_employer() and JobDeadline::max_days() helpers.
* Dev      - The wcb_board_options_for_employer filter runs only while Pro is active.
* Dev      - The REST permalink field is empty for jobs without a public page.
* Dev      - New filter and hook notes are in docs/HOOKS.md.
* Compat   - Aligned with WP Career Board Pro 1.8.4. Install both updates together.

= 1.8.3 - November 2026 =

A fix release for 1.8.2.

* Improve  - Every date and time is saved in UTC and shown in your site's timezone (Settings > General), the same on admin screens, member pages, emails and job pages.
* Improve  - A job deadline now closes at the end of its day in your site's timezone; existing deadlines are converted on update.
* Improve  - The setup wizard's sample data creates no user accounts; with Wbcom Demo Installer active it opens that installer instead, and otherwise adds the same sample companies and jobs.
* Improve  - The setup wizard can create a Jobs menu with Find Jobs, Companies and Post a Job, placed only in an empty menu location.
* Improve  - Wizard sample jobs and companies are dated across recent weeks instead of all today.
* Fix      - The Users screen in wp-admin no longer stops with a fatal error when another plugin saved a role without a name.
* Fix      - Category, location and type names with an ampersand or quote read correctly on Find Jobs filter pills, job cards, company pages and in the REST API.
* Fix      - Becoming an employer or candidate keeps the site's default role, and members who lost it get it back as soon as you update, unless the default role can write posts (Contributor or higher).
* Fix      - The job forms keep what an employer typed through a page refresh or an ended login, with a Start over button.
* Fix      - Saving a member on the Edit User screen no longer drops their Employer or Candidate role; new Career Board roles checkboxes add or remove it.
* Fix      - A cover letter or candidate bio keeps its paragraphs and bullet lists after saving, and its editor offers only the formatting that is kept.
* Fix      - A job, application or profile sent from a page left open for hours goes through instead of failing, and an employer signed out mid-post is told so and keeps what they typed.
* Fix      - The editor's block menu follows the site's dark scheme, and text typed in its search is readable on Reign.
* Fix      - The dashboard's Recent Applications names a guest applicant instead of showing (deleted), and an application from a deleted member reads Deleted candidate without a Guest badge.
* Fix      - A visitor applying without an account gets full-width name and email fields in the apply panel.
* Fix      - Candidate and employer dashboards open only tabs that exist on the site, so a link or remembered tab for a Pro feature without Pro lands on Overview.
* Fix      - The plugin's stored version updates after an in-place update through WP-CLI or a host's auto-update.
* Fix      - Posted dates such as "3 hours ago", new-application counts and the guest duplicate check no longer drift by your site's UTC offset.
* Fix      - The email activity log shows dates in the site's date and time format for every admin, not each browser's own format.
* Fix      - Turning Usage Data on or off on the License screen shows its success or error message under the toggle.
* Fix      - Deleting a company removes its headquarters location link, so location counts stay right; links left by earlier deletions are cleared on update.
* Fix      - On Reign 8.0.9 and later, job, company and dashboard pages show one page heading instead of two.
* Fix      - Moving jobs to the default board, on board delete or upgrade, shows straight away on sites whose object cache cannot flush a group.
* Security - WP Career Board and WP Career Board Pro now check the release signature of each update package before WordPress installs it (reporting only in this release; updates install as before).
* Dev      - wp wcb scale seed, benchmark and teardown clear only Career Board data from the object cache instead of the whole site's cache.
* Dev      - Removed the Reign left-panel links, which hooked a filter Reign never had; add Career Board pages to Reign's Left Panel menu in Appearance > Menus.
* Dev      - Callbacks on WordPress filters pass on a non-text value from another plugin instead of stopping the page.
* Dev      - Every time in the wcb/v1 REST API is sent as ISO 8601 with its offset; jobs add deadline_day for date pickers.
* Dev      - The wcb/v1 job field viewer_can_apply is false once the job's deadline has passed.
* Dev      - The email log table has one definition; a re-created table keeps its status and date indexes.
* Dev      - New wcb_title_owning_blocks filter lists blocks that print the page's own heading.
* Dev      - New wcb_display_timezone filter sets the timezone times are shown in, for example each member's own.
* Compat   - Aligned with WP Career Board Pro 1.8.3. Install both updates together.

= 1.8.2 - October 2026 =

A polish release: screens say what happened, data stays in step with its source, emails reach each reader in their language, and plugin controls keep their look on any theme.

* New      - Jobs and Companies Trash views offer Restore and Delete Permanently; Candidates get a Suspended view and Employers a Banned view.
* New      - Job category, type, location, experience and tag lists get an Order column with sorting and a Quick Edit field.
* New      - The Employers Active Jobs number and the Candidates Applications number open that member's own list, with a removable filter chip.
* New      - Settings has a Help group that links to the documentation.
* Improve  - Filtered admin lists and dashboard lists say "No ... match your filters" with Clear filters; "No ... yet" shows only when there is nothing at all.
* Improve  - Emails reach guests in the language they applied in, and each account in its own language or the site language.
* Improve  - Role names and shipped industries are stored in English and shown in each reader's language; a database repair fixes labels saved in another language.
* Improve  - Find Jobs keeps the keyword visible after a reload or from a shared link, as a removable pill that Clear all empties.
* Improve  - A choice answer in a custom field shows its label, and a multi-choice answer lists each choice, on the job page, in admin, the CSV and the REST API.
* Improve  - Custom field groups show for every board in the job form and swap when the board changes; Field Builder fields share one spaced layout.
* Improve  - Employer registration marks required fields, shows inline errors instead of the browser popup, and greets signed-in members with "Set Up Your Profile".
* Improve  - The Emails settings tab has one form and one Save changes button for sender, look and templates.
* Improve  - Buttons, panel links and dashboard controls are at least 40px tall, and plugin controls keep their look on Astra, Kadence and other themes.
* Improve  - Imported salaries read 80,000, $80000, 80k and 1.2m correctly.
* Improve  - Jobs paid in another currency are listed after site-currency jobs under a salary filter or sort, with a note, instead of being dropped.
* Improve  - Too few credits on the employer dashboard comes with a Buy credits button.
* Improve  - My Resumes says Open CV and Replace CV, and Replace CV takes the same PDF, DOC and DOCX files as Upload CV.
* Improve  - Help text names real settings tabs and no longer mentions release numbers.
* Improve  - Update and licence requests go to updates.wbcomdesigns.com, and fall back to wbcomdesigns.com on their own if it cannot be reached.
* Fix      - Jobs, companies, resumes and boards cannot go live without a title, and job forms refuse a minimum salary above the maximum or an empty required field.
* Fix      - Every job stores its board, so the board filter finds jobs saved in wp-admin; an upgrade step repairs older jobs.
* Fix      - Deleting the default board hands the role to a live board instead of leaving jobs without one.
* Fix      - Two board moves at once leave the job on the board it is charged for.
* Fix      - Renaming a company updates the name on its jobs, and job pages no longer link to a draft or trashed company.
* Fix      - Passing a company to another owner removes the previous employer's access to its applicants.
* Fix      - Opening a job page counts a view.
* Fix      - Turnstile lets a challenged visitor through.
* Fix      - The email confirmation link says the email is confirmed when it is opened in another browser.
* Fix      - Job Form (Simple) sends a typed Other location.
* Fix      - Email template folders added through the template folders filter are used.
* Fix      - A candidate with published blog posts keeps their author page, and members with only applications are left out of the users sitemap.
* Fix      - The employer applications panel lets go of an applicant hidden by a filter, so actions never apply to someone out of view.
* Fix      - Deleting a note is offered only to members who may delete it, with a reason when a delete fails.
* Fix      - Saving email choices keeps the setting of an email that is hidden right now.
* Fix      - Settings selects, the Job Search Hero and side-by-side dashboard panels fit their space on phones and tablets.
* Fix      - Our own admin notices show on Career Board screens.
* Fix      - Job Type screens read Edit Job Type and Add New Job Type, and the menu reads Job Categories.
* Fix      - wp wcb job list and wp wcb application list print an empty list for JSON, CSV and ids output when nothing matches.
* Fix      - A cover letter, job description or profile typed right before clicking Submit or Save is sent in full, on the site and in the wp-admin job editor.
* Fix      - Jobs set to No expiry stay published on MariaDB servers instead of expiring at the next hourly check; an upgrade step republishes the ones already expired.
* Fix      - Jobs published by a moderator's approval or from the admin editor appear in the BuddyPress activity stream, once per job.
* Fix      - The Highest salary sort lists the best-paid jobs first and jobs without a salary last, including jobs with no currency set.
* Fix      - Job cards for jobs without a company show the job's initials instead of a question mark.
* Fix      - On phones and tablets the whole Filters heading opens and closes the filter panel, with a larger tap target and the open state announced to screen readers.
* Fix      - The candidate dashboard shows a My Resumes count and requests job alerts only on sites that offer them.
* Fix      - The employer dashboard shows a Saved resumes tab only on sites with resumes.
* Fix      - The sign-up role cards only describe features your site offers.
* Fix      - The apply form only offers resume options your site can send.
* Fix      - Candidates see a message when their profile could not be saved.
* Fix      - Application counts in the employer job picker are no longer cut off.
* Fix      - The Employers screen no longer counts people whose user account was deleted.
* Fix      - License activation errors show on the License screen, so you can see why a key was not accepted.
* Fix      - Searching applications finds guest applicants by name or email.
* Fix      - Email activity log times show in the site's timezone instead of the viewer's.
* Fix      - The email templates list fits narrow screens, with every column reachable without sideways scrolling.
* Fix      - On phones, choosing a Settings tab scrolls straight to that tab's options.
* Fix      - Banning an employer asks you to confirm first, and a banned member sees an account suspended message instead of a prompt to register.
* Fix      - The setup wizard no longer pre-selects demo content on a site that already has jobs.
* Fix      - History retention counts days in site time, so sites west of UTC keep their history for the full window.
* Security - A guest's job page no longer carries resume data, and account deletions are written to the privacy log.
* Dev      - New filters wcb_docs_url, wcb_job_single_sidebar_cta and wcb_client_ip_trusted_hops, and helper JobsMeta::parse_amount().
* Dev      - Shared helpers for Pro: PrivateFiles::CV_MIMES, RequiredTitle::TYPES, the ListEmptyState trait and one block registration loop.
* Dev      - Translation-ready: every string in the POT, with de_DE, es_ES, fr_FR, ko_KR and nl_NL complete.
* Compat   - Aligned with WP Career Board Pro 1.8.2. Install both updates together.

= 1.8.1 - October 2026 =

Employers can run several companies, a redesigned employer and candidate dashboard, and fixes from QA and our own review.

* New      - Employers can run several companies; the dashboard, applications and Post a Job cover all of them.
* New      - Find Jobs and the search bar accept several job categories at once.
* New      - Employer Overview shows what needs attention: applications waiting for review and jobs closing within 7 days.
* New      - Site admins post, move, republish and feature jobs for free.
* New      - Post a Job has a formatting toolbar for the description.
* New      - Moderators get a Review jobs link on their dashboard.
* New      - Employers can pick their own application deadline, up to the board's listing length.
* New      - Admin job editor: Apply URL and Apply Email fields, and a No expiry option.
* New      - Order field for job categories, types, locations, experience levels and tags; experience levels default to seniority order.
* New      - Child categories and locations nest under their parent in every filter and form, with a search box for long category lists.
* New      - View resume link on the admin application screen and in the Applications list.
* Improve  - Every Overview figure opens the list it counts, including this week's applications.
* Improve  - Dashboard rows show one main action with the rest in a menu, and every empty list says what to do next.
* Improve  - Applications opens the newest applicant on desktop, in one clean panel where an unrated applicant shows empty stars.
* Improve  - Credits appear on the employer dashboard only when a board charges or the employer holds credits.
* Improve  - Find Jobs filters stay in view while you scroll, long filter groups fold, and active filters sit beside Clear all.
* Improve  - Links and labels in the site's brand colour stay readable on any accent colour, in light and dark mode.
* Improve  - Employers only see the Saved tabs they can use.
* Improve  - Members are shown by their name or "A candidate", never by their login, and candidates show their resume photo.
* Improve  - Job pages show typed dash lists as bullet points and one main Apply button.
* Improve  - Load More is a real next-page link, so job pages work without JavaScript and can be crawled. New sites show 12 jobs per page.
* Improve  - Find Jobs filters are kept in the address bar: shared links open with the same filters and Back restores them.
* Improve  - Saved Companies show the company logo and Saved Resumes show the candidate's photo.
* Improve  - A job located Remote is always treated as remote, on the job page, in filters, search, feeds and Google for Jobs.
* Improve  - Failed saves, removals and status changes now tell the member instead of failing silently.
* Fix      - A company stored with a type label (such as Private) showed "Select type" on its profile.
* Fix      - A row's menu on the last row of a list was cut off, so Withdraw, Delete and Remove could not be reached.
* Fix      - Taking a company off the site now closes its jobs, and unreviewed jobs go to draft.
* Fix      - Unfeatured jobs no longer sort below older jobs.
* Fix      - Editing a live job no longer asks for credits.
* Fix      - Job excerpts and Google job markup no longer show raw shortcode text.
* Fix      - Text contrast on BuddyX, BuddyX Pro and Twenty Twenty-Five.
* Fix      - Setup wizard was blank on Windows servers and symlinked installs.
* Fix      - Request data export button on the candidate dashboard did nothing.
* Fix      - Headers already sent warning when dismissing or unpublishing a reported job and when trashing companies in bulk.
* Fix      - Members who applied or built a resume were missing from the admin Candidates screen.
* Fix      - Deleting a user left their jobs and companies public; jobs now close and companies return to draft unless reassigned.
* Fix      - A guest using an email that already has an account is asked to sign in instead of creating an unlinked application.
* Fix      - Employer applications panel lost its filters when a status had no applications.
* Fix      - Admin-created jobs used USD instead of the site currency, rejected salaries that were not multiples of 1000, and never expired without a deadline.
* Fix      - Save Job no longer shows to employers, who cannot use it.
* Fix      - Copy Link did not work on sites without HTTPS.
* Fix      - Dashboard tabs: every tab updates the address, Notifications can be linked, and the Overview tab no longer flashes on reload.
* Fix      - Welcome card no longer pops in and shifts the candidate dashboard.
* Fix      - Notification times read one unit too small.
* Fix      - Jobs list counts stay correct after approving or rejecting inline; the Jobs search box has a placeholder.
* Fix      - Spacing on the Delete my account form and on settings cards.
* Fix      - Saved Companies on the candidate dashboard did not show the industry.
* Fix      - Updates screen warning from the bundled licensing library.
* Security - Through the WordPress REST API, only an admin can set a job's company, board or featured flag.
* Security - Free posting for admins applies only when an admin acts, not when someone else acts on an admin's job.
* Security - Job descriptions run shortcodes only for authors trusted with unfiltered HTML.
* Security - The confirmation email link signs in only the browser that created the account.
* Security - Visitor IP from a proxy header uses the address your own proxy added.
* Security - Private job details, applicant counts, private profiles and repeat guest applications no longer reveal anything through REST answers.
* Security - Private documents always download instead of opening in the browser.
* Dev      - GET /wcb/v1/employers/me/applications accepts since_days, and the filter wcb_company_types sets the company type list.
* Dev      - New filter wcb_candidate_resume_url and helper JobDeadline::default_end_for_board().
* Dev      - Contract checks in local CI catch silent failures, unstyled classes, unbound actions, redirects inside admin screens and brand colour used as text.

= 1.8.0 - September 2026 =

A large reliability, safety and presentation release: one rule per job, application and candidate, safer accounts and files, paid Featured, a setup wizard, and one consistent look on every theme.

* New      - Setup wizard with safer defaults, regrouped settings and a clean uninstall.
* New      - Credits tab with buy links wherever a job needs credits, paid Featured jobs, and featured jobs listed first everywhere.
* New      - Private hiring notes and a 1-5 rating on each application, plus an employer CSV export of applications.
* New      - Rejection email, guest status emails, welcome and account-deletion emails, and per-member email preferences.
* New      - Email editor preview, and every email is built in the recipient's own language.
* New      - One Brand setting for emails, the app and the PWA.
* New      - Google for Jobs markup built from the job's own data, with admin controls.
* New      - Expired jobs show a closed page instead of a 404, and employers are warned before a job ends.
* New      - WP Job Manager import brings closed jobs, pay units, company pages and applications.
* New      - Alert me saves the whole search, including the guest email.
* New      - Pipeline link on each dashboard job row.
* New      - A Site Health check flags a theme's copy of a Career Board template once it falls behind the plugin's.
* New      - Visitor IP address setting, so per-IP limits see the real visitor behind a proxy or CDN.
* Improve  - One job search for every surface; filters no longer bury results, featured jobs lead a keyword search, and the salary filter compares pay per year.
* Improve  - Application lists, counts and the applications board work at any size and with keyboard and touch.
* Improve  - One shared page container, heading scale, card, button, form field and control height across every theme, including block themes.
* Improve  - Status, danger and small text pass WCAG AA contrast on every theme, and every tap target is at least 40px.
* Improve  - The notification bell shows a relative time instead of a raw timestamp.
* Improve  - Admin dashboard totals, candidate and employer counts and the companies list stay fast on large sites.
* Improve  - Translation ready: currency names, the import log, the email pager and every admin string are translatable.
* Fix      - Block scripts and styles now load with the plugin version, so browsers pick up changes after an update.
* Fix      - Post a Job saves the description editor before Next or Publish, and a double-click no longer creates two jobs or skips a step.
* Fix      - Screening questions render real controls, store the chosen answer and show it to the employer.
* Fix      - Salaries are never rounded, including values in the millions.
* Fix      - Guests see a sign-in link for saving jobs, and apply follows the Require login to apply setting everywhere.
* Fix      - Candidates see the post-apply job alert prompt again.
* Fix      - A copy missing its bundled update library no longer takes the site down; automatic updates pause and admins are told to reinstall.
* Fix      - The application edit screen and the block editor no longer write notices to the debug log.
* Fix      - Cancel or Escape on a confirm dialog no longer carries out the action, and destructive dialogs open with Cancel focused.
* Fix      - Legacy featured jobs without a start date now expire.
* Fix      - Resume import requires Pro on REST and WP-CLI, matching the admin screen.
* Fix      - Shortcode attributes map to the block's settings correctly.
* Security - Candidate CVs and files live in private storage behind a gated download.
* Security - Changing a member's email or password requires the current password, including on the REST user route.
* Security - A wrong password no longer reveals whether an unconfirmed account exists, and a lost confirmation email can be re-sent.
* Security - Uploads accept images only where images are expected, with shared per-IP limits and a private app config.
* Security - Employers cannot apply to jobs, required questions are enforced on the server, and apply and notes are protected against double submission.
* Security - Banned employers' listings stay hidden, suspended candidates and hidden companies are off the REST API, and only established reporters count toward auto-hide.
* Security - Personal data export and erasure cover every Career Board record, and deleted accounts anonymise their applications.
* Security - Signed-out visitors can no longer list guest applications through the candidate applications endpoint.
* Security - Employers can no longer publish a job past moderation by closing and reopening it.
* Security - Guest applications move to a new account only after that account confirms its email address.
* Security - The private file link serves only candidate files, not other attachments.
* Security - The job and company blocks no longer show unpublished posts named in a shortcode.
* Security - Bulk Approve on the Jobs screen only acts on jobs.
* Dev      - Community notification contract so a notification center gets one signal per event, and every status change fires wcb_application_status_updated.
* Dev      - Hooks for custom field details and filter chips.
* Dev      - RTL stylesheets are generated at build time.

= 1.7.2 - September 2026 =

Fixes the notification sender and confirms support for WordPress 7.1.

* Fix      - The From Name and From Email set under Settings > Notifications now apply to every Career Board email. Applications, job alerts, deadline reminders and expiry notices were being sent from the WordPress default address instead.
* Fix      - The notification sender no longer changes the sender of other emails on the site, such as password resets or other plugins' mail.
* Dev      - wp wcb scale seed now uses the setup wizard's job type names, so a site that has run both no longer shows duplicate Job Type filters.
* Compat   - Tested with WordPress 7.1.

= 1.7.1 - September 2026 =

Companion-app parity release: members can now do in the app what they can do on the website, with a wave of frontend, admin and data-integrity fixes alongside it.

* New      - Site owners can add, rename and retire the industries offered on job and company forms, from Settings > Industries. They were previously fixed in code, and a retired industry kept reappearing as a directory filter.
* New      - Employers can set an opt-in cap on how many jobs they keep active at once, superseded automatically when credits are in use.
* New      - Application custom-field answers are readable in the employer dashboard, the admin application screen and the REST API. They were saved but never shown anywhere.
* New      - The statuses an employer can set on an application are published to companion apps, so an app shows your site's statuses in your site's language instead of its own built-in list.
* New      - Members can delete their own account from the candidate dashboard, with a 14 day grace period they can cancel during. Previously the button only queued a request for an administrator to action by hand.
* New      - New Settings > Mobile App tab: brand the companion app with an accent colour, logo, sign-in background and dark mode default, and publish your terms, privacy policy, community guidelines and abuse contact. These were served to the app with no way to set them.
* New      - New Settings > Privacy tab: read the GDPR request log, see which accounts are scheduled for deletion, and cancel a pending deletion.
* New      - Content width for Career Board pages is now a setting under Settings > Job Listings, where 0 follows your theme. It was previously changeable only in code.
* Improve  - Signing in to the app with your website password is now an opt-in setting, off by default, with a switch under Settings > Job Listings. The app's "Connect with WordPress" option still works without it.
* Improve  - Signing out of the app now revokes that device's access key on the site, instead of leaving it valid until someone deletes it by hand.
* Improve  - Sign-in rate limits read the real visitor address behind a proxy once you name your proxy's header, and both limits are adjustable. On a site behind Cloudflare or a load balancer the old behaviour could lock out every member at once.
* Improve  - The company directory and the single company API now return the same localised industry, size and verification labels. The single company response previously returned raw values such as "technology".
* Improve  - Employer application lists accept page and per_page properly instead of silently returning only the most recent 20.
* Improve  - Faster on large sites: deadline reminders resolve their recipients in one indexed query, AI applicant scoring is queued once per job instead of once per applicant, the Boards admin list batches its job and stage counts, and several list queries no longer defeat their database index.
* Improve  - Searching the admin Applications list is far faster on large sites, and no longer scans every job and user row on each search.
* Improve  - Settings buttons across the plugin now carry the plugin's own button styling, and the License tab controls match the settings design instead of rendering as unstyled WordPress defaults.
* Improve  - Other plugins' admin notices no longer crowd Career Board screens. The plugin's own success and error messages still show.
* Improve  - Member reports can be dismissed from the Candidates screen. Nothing ever cleared them, so the warning badge was permanent.
* Fix      - The company directory showed the wrong number of open positions on every card wherever one person created the company profiles. Counts now follow the job to company link.
* Fix      - Load more on a company profile no longer lists other companies' jobs.
* Fix      - Applications now appear on the Kanban board, and new boards ship with a default set of pipeline stages instead of none.
* Fix      - Jobs and resumes are geocoded whenever they are saved, including from wp-admin, not only when created through the API.
* Fix      - Posting a job no longer loses the link to your company when the company profile was created by an import, an administrator or the setup wizard.
* Fix      - Jobs imported from WP Job Manager now trigger the same follow-up actions as jobs created normally, so alerts and geocoding run for them.
* Fix      - Scheduled account deletions survive deactivating and reactivating the plugin.
* Fix      - Bullet and numbered lists in job descriptions render as lists again instead of flat, unindented lines.
* Fix      - Excerpts no longer run words together where two paragraphs meet, on job cards, the single job page, social share previews and the API.
* Fix      - Company names containing an ampersand displayed as "&#038;" on job cards, and the upgrade routine rewrote correct names into that form.
* Fix      - Employers saw job titles as raw codes such as "&#8211;" in their applications list, and the same routine wrote entity-encoded company names into the database where they reached every visitor. Names already stored that way are repaired on update.
* Fix      - Job alerts matched the saved search against an encoded title, so an alert for a term containing an ampersand never matched and no mail was sent.
* Fix      - Three dropdowns on Reign rendered as plain boxes with no arrow, including the resume picker on the apply form, because the plugin overwrote the arrow the theme supplies.
* Fix      - The employer login redirect no longer overrides the site's own login-redirect setting or another plugin's. Employers with no other destination set still land on the employer dashboard.
* Fix      - The bookmark button no longer overlaps long job titles on listing cards.
* Fix      - The largest company-size filter on the company directory returned nothing, because it offered a value the admin screen never saves.
* Fix      - Company sizes of 5,001 or more employees showed as a raw "5001+" everywhere except the company profile block.
* Fix      - Career Board blocks placed in a widget area, template part or page-builder region now pick up the Reign and BuddyX Pro styling, which previously loaded only inside post content.
* Fix      - The Resumes admin screen offered "Search Posts" and other generic wording where it should say Resumes.
* Fix      - The Companies page the plugin creates was unreachable, because it took the same address as the company directory and WordPress served the directory instead. Existing sites are repaired on update, and no working link changes.
* Fix      - New sites were set up with two competing sets of job filters on the same page, backed by two mechanisms that never agreed.
* Fix      - Saving the Pages tab on a site without Pro cleared the resume archive page setting.
* Fix      - Defaults disagreed between the website and the companion app. The app was told application withdrawal was off while the website allowed it, and job lists returned 15 per page over the API against 10 on the page.
* Fix      - The captcha setting never reached the companion app, so the app was told no captcha was required and its submissions were then rejected for a missing token.
* Fix      - A theme's own job, company and resume templates are used again instead of being replaced by the plugin's copies, which the plugin's own documentation had always promised.
* Fix      - On a site without Pro, a Get Job Alerts card and a Saved Resumes tab pointed at features that are not installed.
* Fix      - Saving a Career Board settings tab now keeps you on that tab. It previously returned you to whichever tab the page opened with, so the panel you had just saved was not the one you were looking at.
* Security - Job alerts could be edited or deleted by any signed-in candidate, not only their owner.
* Security - The Kanban board could be read by employers who did not own the job, exposing other employers' applicant details.
* Security - Applications were readable by anonymous callers through the WordPress REST API, exposing applicant names, email addresses and cover letters.
* Security - Resumes no candidate had opted to list were served by the WordPress REST API and advertised in the sitemap. A resume also stayed readable by its direct link or ID even once the listing was narrowed, so the opt-in is now enforced on every way a resume can be read.
* Security - Suspended members could still bookmark jobs and upload a resume, and the candidate role requirement was ignored on both.
* Dev      - New `wcb_employer_login_redirect_enabled` filter turns the employer login redirect off entirely, for sites that route employers somewhere else.
* Dev      - REST arguments now enforce the minimum, maximum and allowed values they declare. Requests that exceed a declared page size return a clear error instead of being silently trimmed.
* Dev      - Companion apps can discover the resume section structure from the API, so a client can build a resume form without hardcoding field names, and a site that adds its own section gets it automatically.
* Dev      - New filters for sign-in limits, the trusted proxy header, employer-settable statuses, and the resume schema.
* Dev      - The wcb_industries filter still runs after the saved setting, so a site that filters the list in PHP keeps precedence over the admin screen.
* Dev      - The wcb_guest_applications_claimed action is now documented in the hook reference.
* Dev      - The company-archive and company-profile blocks declared incomplete editor dependencies and loaded correctly only by accident of load order.
* Dev      - New wcb_resume_rest_query_args and wcb_resume_sitemap_query_args filters for the resume listing narrowings.
* Dev      - New wcb_scale_ops and wcb_scale_budgets filters let an addon register its own hot paths with wp wcb scale benchmark.

= 1.7.0 - July 2026 =

Mobile-ready release: a REST surface for companion apps, member moderation and in-app account deletion, plus a large-database performance pass.

* New      - Full mobile REST API for companion apps, including an app-config endpoint and viewer-relative fields on job cards.
* New      - Members can report other members, and site owners can block members and suspend candidates.
* New      - Members can delete their own account from within the app.
* New      - Guest applications are linked to a member account automatically when someone registers with the same email address.
* New      - Server-side content filtering for job listings.
* Improve  - Employers can see and manage their jobs and applications before creating a company profile.
* Improve  - Accessibility pass across the frontend with stronger text contrast and 40px minimum tap targets.
* Improve  - Faster on large sites through indexed application lookups, a version-keyed company-list cache, collapsed application-count queries, and primed user caches that remove per-row lookups.
* Improve  - Old job-view records are pruned automatically on a daily schedule.
* Fix      - Fatal error "EmailJobAlert contains 2 abstract methods" when this version runs alongside an older Pro build (1.5.x). The email base class now ships safe defaults for get_default_body() and get_merge_tags() instead of abstract declarations, so older Pro email classes keep loading.
* Fix      - The employer dashboard no longer shows a "set up your company profile first" prompt next to a list of the employer's existing jobs.
* Fix      - The public company directory reflects brand edits (tagline, industry, size, location) immediately instead of after a cache delay.
* Fix      - Freshly created jobs no longer report an invalid 1970 date over the REST API.
* Fix      - The single job page shows a fallback in the About This Role section when the description is empty.
* Fix      - The Employers admin screen lists job authors, not only accounts that hold the employer role.
* Fix      - The jobs archive no longer returns a 404 after the plugin is reactivated.
* Fix      - Bookmarked jobs return their salary and remote fields.
* Fix      - The setup wizard creates the Employer Registration page and its previews match the live pages.
* Fix      - The admin email log loads correctly on plain permalinks.
* Fix      - CSV exports are compatible with PHP 8.4 and later.
* Security - Job listing and application detail reads are scoped to their owner.
* Security - Blocked members can no longer see listings or single jobs on the server-rendered frontend.
* Dev      - New release gate freezes the email base-class abstract contract so a cross-version fatal of this kind cannot ship again.
* Compat   - Aligned with WP Career Board Pro 1.7.0. Install both updates together.

= 1.6.0 - July 2026 =

Translation-ready release with editable notification emails and the plugins-screen license link restored.

* New      - The plugin is now fully translation-ready and bundles German, French, Spanish, Dutch and Korean translations; every interface string loads through WordPress's standard translation system.
* New      - Notification email bodies are now editable per template from the Emails settings, each with a ready-to-use default.
* Fix      - Notification emails no longer send with an empty body; the message body falls back to a sensible default when left blank.
* Fix      - The "Manage License" link is back on the WP Career Board plugins-screen row and opens a modal prefilled with the community update key, with no missing assets. Automatic updates are unaffected.
* Dev      - New wcb_default_filter_order filter to reorder the job-listings filter groups.
* Dev      - New wcb:results JavaScript event fires after each job-listings fetch with the matched job IDs.
* Compat   - Aligned with WP Career Board Pro 1.6.0. Install both updates together.

= 1.5.0 - June 2026 =

Admin design-system pass and dark-mode polish for the in-house themes.

* Improve  - Unified the admin colour tokens onto the same canonical namespace as the frontend, so admin and frontend theme consistently from one source.
* Improve  - Admin buttons now meet the 40px minimum tap target, and the bookmark, layout, view-switch and settings-toggle controls show a keyboard focus ring.
* Improve  - Admin status badges and the application detail screen now use the semantic colour tokens.
* Fix      - Tinted banners (onboarding notice, form success message, status badges) are now readable in BuddyX and BuddyX Pro dark mode instead of showing light text on a light background.
* Fix      - The recommended jobs grid no longer collapses its columns to zero width.
* Fix      - The settings toggle knob and setup-wizard controls now position correctly under right-to-left languages.
* Fix      - The application detail labels and borders no longer fall back to the wrong colour on the post edit screen.
* Dev      - Consolidated the responsive breakpoints to a single 640px boundary and removed duplicated and dead CSS rules.
* Dev      - Refreshed the documentation dashboard screenshots (candidate and employer) to the new 1.5.0 UI.
* Compat   - Aligned with WP Career Board Pro 1.5.0. Install both updates together.

= 1.4.6 - June 2026 =

* Compat   - Aligned with WP Career Board Pro 1.4.6 (Field Builder: define custom fields once and hide them per board). No functional changes in the free plugin. Install both updates together.

= 1.4.5 - June 2026 =

* Fix      - BuddyX 5.1 theme compatibility. The plugin now maps its colors to BuddyX 5.1's token system (and dark mode), so dashboard navigation labels, "View all" links and sidebar buttons render legibly instead of white-on-white or as solid coral pills.
* Fix      - Custom fields added with the Pro Field Builder now render and save correctly on forms for every field type - dropdown, multi-select, date range, salary range, video URL, file link, location and repeater. Several previously rendered as a plain text box and some did not save.
* Compat   - Aligned with WP Career Board Pro 1.4.5. Install both updates together.

= 1.4.4 - June 2026 =

* Fix      - The empty-state "Clear filters" button label stays legible under themes that force a button text color (such as BuddyX). The label now tracks the painted color instead of rendering blank.
* Compat   - Aligned with WP Career Board Pro 1.4.4. Install both updates together.

= 1.4.3 - June 2026 =

* New      - Customizable Job Listings filter sidebar. Reorder the filter groups (Job type, Experience, Category, Tags, Location, Job board, Salary) and hide any you do not need, per block, from the block settings.
* Improve  - WP Career Board now adapts to BuddyX and BuddyX Pro 5.1 light and dark color modes. Card avatars, dashboards, buttons, and widgets re-color correctly in dark mode; previously only Reign's dark mode was handled.
* Fix      - The job listings block no longer emits PHP warnings when it renders with no matching jobs. The empty-state markup referenced job-loop variables that were out of scope.
* Dev      - New wcb_notification_created action fires whenever a notification is created so a central notification center (BuddyNext) can mirror Career Board notifications.
* Compat   - Aligned with WP Career Board Pro 1.4.3. Install both updates together.

= 1.4.2 - June 2026 =

Fix for the employer ban control.

* Fix      - Banning an employer now takes effect. The Employers admin screen gains Ban and Unban actions (row and bulk) plus a Status column; banning sets the flag the permission layer already enforced, so a banned employer immediately loses every Career Board ability. Previously the gate read a ban flag that no admin action ever set.

= 1.4.1 - June 2026 =

Maintenance release. Build and packaging hardening only, no functional changes.

* Dev      - Release packaging unified onto a single .distignore contract used for both development and release builds, with a completeness gate that verifies every required template, library, and config file is present in the package.

= 1.4.0 - June 2026 =

AI-assisted hiring on the dashboard (applicant ranking, TL;DR summaries, AI cover letters), a List/Board Kanban for applications, any logged-in member can apply, plus onboarding, layout, and email fixes.

* New      - Any logged-in member can apply to jobs, save jobs, build a resume, and use the candidate dashboard without a dedicated Candidate role - ideal when the job board is part of a community site.
* New      - "Require Candidate Role" setting (and the wcb_candidate_requires_role filter) to reserve the candidate experience for the Candidate role when you want stricter separation.
* Improve  - Apply with a saved resume in one tap: your most recent resume is pre-selected, and resumes built in the Resume Builder no longer have to be exported to PDF first - the PDF is generated and attached automatically on apply (Pro).
* Improve  - Employers can review an applicant's full resume on the site: the application view adds a "View Resume" link to the candidate's public profile alongside the download.
* Fix      - Resumes imported from WP Job Manager Resumes no longer appear blank - their experience and education now render on the public profile, in the PDF, and in the employer's application view.
* New      - Install or remove the demo/sample data straight from Career Board > Settings, without re-running the setup wizard.
* Fix      - "Generate with AI" on the job form now completes and fills the description editor - the request no longer aborts mid-generation, and the generated text is pushed into the rich editor.
* Fix      - Job descriptions (AI-generated and demo) now render as structured content - headings, paragraphs, and bullet lists - instead of one wall of text. The editor parses the structure and the sample data ships as clean HTML.
* Dev      - Sample-data install/remove now fire `wcb_sample_data_installed` / `wcb_sample_data_removed` so add-ons (Pro) can seed and clean up their own demo content alongside the sample set.
* Dev      - POST /wcb/v1/jobs now returns HTTP 201 on successful job creation, matching the resume endpoint and standard REST conventions.
* Improve  - Applying without a saved resume now shows a clear "Build a resume" link (to your dashboard) instead of a dead-end "No resume found" message - the file-upload option stays available.
* Improve  - Candidate dashboard empty states ("No applications yet", "No saved jobs yet") now link to "Browse jobs" so there is always an obvious next step.
* Improve  - Changing an applicant's status now confirms it saved ("Status updated. The candidate has been notified.") instead of silently updating the dropdown.
* Improve  - The Anti-Spam settings tab now uses the same card layout as the rest of Settings (it was rendering as bare headings and fields), and the reCAPTCHA fields link to where to get the keys.
* Improve  - Non-employers who open the Employer Dashboard or Post a Job now get a helpful message with a "Register as an employer" link (and a route back to the candidate dashboard) instead of a dead-end "no permission" message.
* Improve  - Resume options no longer look split between free and pro: the "Public Resume Archive" toggle moved to Settings > Resumes (Pro) with the other resume options, and the upload-size field was relabeled "Application Resume File Size" to make clear it controls the file attached to a job application (a free feature).
* Improve  - The Employer Dashboard overview now guides a new employer from the landing screen: "Set Up Company Profile" before a company exists, then "Post Your First Job" once it is ready (these calls to action were previously only on the My Jobs tab).
* Fix      - Employer Dashboard overview stat cards now count the employer's own jobs and applications, matching the lists below; they previously counted by company and could under-report when a job was not yet linked to the company.
* New      - Employer Dashboard: rank a job's applicants by AI fit (requires Pro and an AI provider). Each applicant shows a fit-score badge, the list sorts best-first, and the applicant detail shows the reasoning.
* New      - Candidate Dashboard: a "Recommended for you" set of AI-matched jobs on the overview (requires Pro and an embedding provider).
* New      - Employer Dashboard shows each applicant's AI fit score and a one-line TL;DR summary on load once scored, sorted best-first (requires Pro and an AI provider).
* New      - Apply panel: a "Write with AI" button drafts a cover letter from the candidate's resume and the job, ready to edit before applying (requires Pro and an AI provider).
* New      - Employer Dashboard Applications now has a List / Board toggle. The Board groups applicants into status columns (Submitted, Reviewing, Shortlisted, Hired, Rejected); drag a card to change an applicant's status, and the board, list, status emails, and AI ranking all stay in sync.
* Fix      - The admin email "Test Send" no longer logs a PHP warning when previewing the application-received template (a candidate_name preview variable was missing). Real notification sends were unaffected.
* Fix      - Apply drawer: the cover letter no longer touches the Submit button (restored the spacing the rich editor had dropped).
* New      - Delete a single notification or clear all of them from the dashboard Notifications panel.
* Improve  - Notifications panel redesign with clearer read and unread states, Mark all read and Clear all controls, and an always-visible per-row delete button (40px tap target on mobile).
* Fix      - Notifications that pointed at the homepage now render non-clickable instead of bouncing to the home page.
* Fix      - Dashboard block scripts and styles now cache-bust on each release, so updates reach browsers that cached an earlier version.
* Compat   - Aligned with WP Career Board Pro 1.4.0. Install both updates together.

= 1.3.0 - June 2026 =

Account self-service in the dashboard, clearer job moderation, and a batch of My Jobs / applications data fixes.

* New      - Account Settings now lets candidates and employers update their display name and email and change their password directly in the dashboard, instead of being sent off to wp-login.
* New      - Rejected job listings show as "Rejected" (not "Draft") in the employer dashboard, with a Resubmit action; resubmitting sends the job back for admin approval instead of publishing it directly.
* Improve  - Resume Builder no longer renders a doubled card frame when embedded in the dashboard, and the remove-entry icon now renders reliably.
* Improve  - Consistent spacing above the single-job sidebar widget titles.
* Fix      - Employer "My Applications" no longer surfaced another employer's application when you had none; the job-to-application lookup is now type-safe.
* Fix      - A job posted before you saved a company profile is now adopted into My Jobs when the company is created, instead of staying invisible.
* Fix      - A newly posted job now appears in My Jobs immediately, without a manual page reload.
* Fix      - Saving a company from its profile page now persists across reloads.
* Compat   - Aligned with WP Career Board Pro 1.3.0. Install both updates together.

= 1.2.0 - May 2026 =

First public release after 1.0.x. Adds the single-page job form, bulk applicant CSV export, salary range slider, application deadline reminders, guest resume uploads, automatic featured-listing expiry, a rebuilt admin Edit Application screen, modular widgets, rich RSS, WPML / Polylang config, page-builder compatibility for every shortcode, REST envelope cleanup, mobile reading-order fixes, and the bug-fix and BuddyPress-integration roll-up that was queued behind 1.1.x.

* New      - Single-page job posting form. Drop a one-screen form into any sidebar, modal, partner page, or page builder via the new "Job Form (Single-Page)" block or [wcb_job_form_simple] shortcode. Sits alongside the existing multi-step wizard.
* New      - Bulk applicant CSV export. Select applications in the admin list table and download a UTF-8 spreadsheet with applicant name, email, job, status, applied date, cover letter, and resume URL.
* New      - Salary range slider on the Find Jobs page so candidates can filter by minimum and maximum salary live, with chip pills showing the active range.
* New      - Application deadline reminder emails. Candidates who saved a job but have not applied get a 3-day and 1-day-out reminder automatically via daily cron.
* New      - Resume upload on the apply form for guests. The previous build only accepted resumes from logged-in candidates. PDF, DOC, and DOCX, with configurable required-vs-optional and size cap up to 20 MB.
* New      - Featured listings now expire automatically after a configurable duration (default 30 days), setting up Featured as a real time-bound paid SKU.
* New      - Rebuilt Edit Application admin screen. Applicant card with avatar and contact info, cover letter, resume preview with Open / Download, status changer, quick-action buttons (Shortlist / Mark Hired / Reject / Message), and full status history. Replaces the previously empty native post-edit screen.
* New      - Modular widget system. Every component on the rebuilt application screen also works as a [wcb_widget id="..."] shortcode on any page.
* New      - Rich RSS at /jobs/feed/ with company, salary (currency, period, min, max), location, type, category, tags, experience, deadline, and apply URL. Works in any RSS reader, IFTTT, or Zapier flow.
* New      - WPML / Polylang config so multilingual sites can translate job board CPTs, taxonomies, and key strings out of the box.
* New      - Page-builder compatibility. Every shortcode ([wcb_job_listings], [wcb_job_form], [wcb_job_form_simple], etc.) now accepts attributes and forwards them to the block, so Elementor, Divi, Bricks, Beaver Builder, and classic editor users can scope blocks (e.g. [wcb_job_listings boardId="42" perPage="6"]).
* New      - boardId and metaFilter attributes on the Job Listings block. Render a board-scoped or custom-relationship-scoped listing anywhere without writing custom code.
* New      - REST ?meta_<key>=<value> query support for the jobs endpoint. Any _wcb_* namespaced meta key is allowed by default; custom meta opts in via the wcb_jobs_allowed_meta_filters filter.
* New      - Custom-field flexibility on every form. Declarative filters (wcb_job_form_fields, wcb_company_form_fields, wcb_candidate_form_fields, wcb_application_form_fields_groups) take a single field-group schema. Add custom fields with one add_filter call.
* New      - Local CI runner via npm run ci. Runs PHP lint, WPCS, PHPStan, and size-limit on the dev workstation before every push.
* Improve  - Site-wide design token system extended with status color triplets, transition tokens, avatar size scale, and theme-aware primary tints. All blocks now token-driven so Reign and BuddyX integrators override one place to restyle the whole plugin.
* Improve  - REST API list endpoints now return a structured envelope with total, pages, and has_more. Legacy X-WCB-Total and X-WCB-TotalPages response headers stay populated for one release cycle for back-compat.
* Improve  - Mobile single-job page reading order corrected. "About This Role" now appears first on phones, previously sat below Job Details / Share / Company. Apply panel z-index lifted above theme toggles so light/dark switchers no longer overlap form fields.
* Improve  - Setup wizard now centers between the admin sidebar and the right edge on wide viewports. Was previously narrow and left-aligned.
* Improve  - Active filter pills on Find Jobs now sit with a comfortable bottom margin above the job cards. Pre-1.2.0 the pill row was flush against the cards.
* Improve  - Company cards on the Companies archive now align their meta chips at the same y-position across the grid regardless of how long each tagline is.
* Improve  - Plugin Check (PCP) and WPCS gates added to GitHub Actions CI alongside the existing PHP lint and PHPStan jobs.
* Improve  - Custom database tables now declare ENGINE=InnoDB explicitly so the plugin works on hosts whose MySQL default storage engine is still MyISAM.
* Improve  - Daily cron now schedules deadline reminders and featured-listing expiry sweeps automatically; deactivation cleanly clears scheduled events.
* Improve  - Filter-panel chevron icons on Find Jobs and Companies now route through the Lucide icon system instead of hand-rolled inline SVGs, so they pick up the same stroke and color tokens as the rest of the UI.
* Fix      - Test Email button on the Emails settings tab now succeeds even when the template is toggled off. Disabled templates were short-circuiting in send() so the row-delta check returned {sent:false} and the JS button painted "Failed". A new AbstractEmail::test_send() public bridge bypasses is_enabled() and marks the log row sent_test so admin previews do not pollute production delivery metrics.
* Fix      - Single job page now lists the Apply Email and routes Apply Now to the external Apply URL when those fields are set on the job.
* Fix      - Boards picker in the job form now hides BuddyPress group boards the employer is not a member of. Pro delivers the filtered list via the new wcb_board_options_for_employer hook.
* Fix      - Buy Credits link in the job form is suppressed when the credit purchase URL is not configured, so the button no longer points at the current page.
* Fix      - Pre-publish credit message ("Posting deducts N credits. Balance after: X (currently Y).") now reads its templates from translated PHP strings, with cost and balance interpolated live from the Wbcom Credits SDK.
* Fix      - Uninstall.php now uses $wpdb->prepare('DROP TABLE IF EXISTS %i', $table) with the WP 6.2+ identifier placeholder.
* Fix      - Removed all manage_options capability fallbacks from REST permission checks. Abilities API is now the single permission source.
* Fix      - Per-page parameter on the jobs list endpoint is now clamped to 100 in the handler. The schema-only maximum was previously a warning, not an enforced cap.
* Fix      - posts_per_page = -1 removed from frontend job query paths (replaced with bounded queries).
* Fix      - BuddyPress group Jobs tab now correctly filters jobs to that group's board. The previous defaultBoardId block attribute was undeclared and silently dropped.
* Fix      - Visual alignment issues on the single-page job form (salary row breaking awkwardly, remote-deadline pair misaligning, button placement).
* Dev      - New filter wcb_board_options_for_employer( array $options, int $user_id ) lets Pro and integrators restrict the job-form Boards picker.
* Dev      - New filter wcb_page_needs_frontend_assets( bool $needs ) lets contexts that render WCB blocks outside post_content (BuddyPress profile and group tabs, page builders that lazy-render) opt into the shared frontend stylesheets so primitives like .wcb-hidden resolve.
* Compat   - Aligned with WP Career Board Pro 1.2.0. Install both updates together.

= 1.0.2 =
* New: Reign Theme dark-mode support - every WCB component (Find Jobs, Find Candidates, employer/candidate dashboards, companies archive, job and resume singles) re-colors cleanly when Reign's `html.dark-mode` class is active, driven by a new `html.dark-mode` token layer in `frontend.css` that maps `--wcb-*` to dark values.
* New: BuddyX Pro theme integration - WCB now inherits BuddyX Pro's theme palette (buttons, cards, borders, text, backgrounds) in both light and dark mode via a token bridge in `integrations/buddyxpro/assets/buddyx-compat.css` that re-maps `--wcb-*` to BuddyX Pro's own variables. WCB primary buttons pick up BuddyX Pro's customizer button color automatically.
* Fix: BuddyX Pro integration never actually loaded - the directory `integrations/buddyx-pro/` was hyphenated but the PSR-4 autoloader expected the case-folded namespace segment `buddyxpro`, so `BuddyxProIntegration::boot()` silently never ran and no BuddyX compatibility CSS was enqueued on BuddyX Pro sites. Directory renamed and paths updated.
* Fix: BuddyX Pro enqueue gate only matched `wcb_job` singular / archive - now mirrors the Reign gate and enqueues compatibility CSS on every WCB CPT (`wcb_job`, `wcb_application`, `wcb_company`, `wcb_resume`) and any page embedding a `wp-career-board/*` or `wcb/*` block.
* Fix: Find-jobs page heading (`.wcb-page-heading`) was flush against the filter chip bar - added `margin-block-start: var(--wcb-space-2xl)` (`lg` on ≤640px) so the heading has breathing room above the search + chips row.
* Fix: Avatar initials on job cards, company cards, job single header, and company profile headers were rendering dark-on-dark in dark mode because the letter color bound to `var(--wcb-base)` which flips to the card color. Letters now hardcoded to white - avatar backgrounds are always a dark slate regardless of mode.
* Fix: `.wcb-page-heading` hardcoded `color: #0f172a` - now uses `var(--wcb-contrast)` so it flips with dark mode instead of staying dark on a dark body.
* Fix: Reign compatibility stylesheet hardcoded `color: #475569 !important` on `.wcb-load-more-btn` and `color: #0f172a` on `.wcb-clear-all:hover` - now token-driven via `var(--wcb-text-secondary)` and `var(--wcb-contrast)` so dark-mode styling flows through.
* Fix: `.wcb-cbadge--type`, `.wcb-cbadge--exp`, and `.wcb-cbadge--location` on job cards hardcoded `#475569` text - now token-driven so the dark-mode surface/text pair stays readable.
* Fix: Current-page WCB block detector (`current_page_has_wcb_block()`) only matched `wp-career-board/*` block comments - now also matches pro `wcb/*` block comments so pages that embed only pro blocks correctly enqueue `wcb-frontend`, `wcb-frontend-tokens`, and `wcb-frontend-components`.
* Fix: Reign integration enqueue gate used a hardcoded list of four free-plugin block names - now triggers on any WCB CPT or any `wp-career-board/*` / `wcb/*` block comment so `reign-compat.css` loads on pro-only pages too.
* Fix: Candidate dashboard had two cyclic CSS custom property declarations (`--wcb-bg-subtle: var(--wcb-bg-subtle, #f8fafc)` and the equivalent for `--wcb-text-secondary`) that resolved to the guaranteed-invalid value in Chrome and left `.wcb-main` with a transparent background, so the dashboard wrapper looked unframed next to the employer dashboard. Local re-declarations removed - both dashboards now cascade identical tokens from `:root`.
* Improvement: Semantic dark-mode token layer - `--wcb-bg-subtle`, `--wcb-bg-hover`, `--wcb-text-secondary`, `--wcb-text-tertiary`, `--wcb-avatar-bg` all get dark variants under `html.dark-mode`, plus translucent `rgba(...)` variants of `--wcb-success-bg`, `--wcb-warning-bg`, `--wcb-danger-bg`, and `--wcb-info-bg` so status badges stay readable on dark cards.
* Fix: Candidate dashboard now gates access via the `wcb_access_candidate_dashboard` ability - employers can no longer reach the candidate dashboard.
* Fix: Job listings search input filtering on the Find Jobs page now matches the `wcb:search` event contract dispatched by the search block (`params.query`), and the listings hydrate from the `wcb_search` URL parameter.
* Fix: Company industry field is now a single source of truth - both the employer dashboard and the admin meta box render the same dropdown of 16 predefined industries from `WCB\Core\Industries::all()`.
* Fix: `wcb-btn--primary` and other variant text colors no longer get clobbered by the wrapper-scoped theme isolation reset - the reset no longer overrides per-variant `color`.
* Fix: EDD SL SDK `plugins_api_filter` no longer fatals on PHP 8+ when the licensing API call fails and the cache is empty (`Attempt to assign property "plugin" on false`).
* Improvement: Listings card typography rebalanced - title bumped to ~19px, description shrunk and muted, card body gap widened, badge contrast retuned to WCAG AA on every background, and the title link tap target raised above the WCAG 2.5.5 AAA threshold.
* Improvement: Accessibility pass - replaced 33 `outline: none` focus-strip sites with `outline: 2px solid transparent` so focus indicators show in Windows High Contrast / forced-colors mode, added missing form labels and ARIA labels across admin and block templates, and gave Interactivity API anchor stubs static aria-labels that hydrate at runtime.

= 1.0.1 =
* Fix: WPCS formatting cleanup across entire codebase (tabs, braces, spacing).
* Fix: Hardcoded localhost URLs replaced with home_url() in seed data.
* Improvement: PHPStan config optimized with explicit source paths.
* Improvement: CI pipeline streamlined to PHP Lint + PHPStan.

= 1.0.0 =
* New: Initial release.
* New: Gutenberg block-first job board with WordPress Interactivity API.
* New: Employer and candidate frontend dashboards.
* New: Full application tracking with five statuses.
* New: Guest applications support.
* New: Company profiles.
* New: BuddyPress and Reign Theme integration.
* New: reCAPTCHA v3 and GDPR export/erasure support.
* New: JobPosting schema.org structured data.
* New: REST API with WordPress Abilities API permissions.
* New: Automatic updates via wbcomdesigns.com.

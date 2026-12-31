# Post a Job

You can post a job in a few minutes from the **Employer Dashboard**. Click **Post a Job** in the sidebar (under Jobs), the **+ Post a Job** button pinned at the bottom of the sidebar, or **Post Your First Job** on the Overview. The setup wizard also creates a standalone **Post a Job** page (`/post-a-job/`) with the same form.

## Before you post

Log in as a user with the **Employer** role. If you are not logged in, the form asks you to sign in. If you are logged in without the Employer role, it links to the employer registration page. You need a company profile before you can post a new job.

## Post a job step by step

The job form is a 4-step wizard: Basics, Details, Categories and Preview. On a phone the step bar shows numbers, and a line under it names the current step. The page carries a **Post a Job** heading (**Edit Job** when you edit) unless your page already has its own title.

### Step 1 - Job Basics

- **Post to Board** - shown only when the site has more than one board.
- **Job title** - the position name (required).
- **Job description** - the role, responsibilities and requirements (required). When the site has AI description tools, a **Generate with AI** button appears here.

### Step 2 - Job Details

- **Salary Range** - optional. Pick a currency, enter a minimum and maximum, and choose the period (Year, Month or Hour). Leave it blank to hide the salary from candidates.
- **Remote-friendly position** - tick this for a remote job.
- **Application Deadline** - pre-filled with the board's listing length, which is also the latest date you can pick. Choose an earlier date to close the job sooner. A later date is not accepted; ask your site admin if you need a longer listing window.
- **Apply URL** - optional. A full link starting with `http://` or `https://` where candidates apply on your own site. The public job page then shows an **Apply on Company Site** button in place of the on-site apply form.
- **Apply Email** - optional. Shown as an **Apply Email** link on the public job page.

### Step 3 - Classify Your Job

- **Category** - the industry or function.
- **Job type** and **Experience Level** - pick from the lists your site offers.
- **Location** - pick a location, or choose **Other (enter manually)** and type one (up to 120 characters). The typed place is added as a location term so the job still appears in location filters, and the job page shows your text. Locations follow the **Order** set under Job Terms. When the site requires a location (the default on new sites), a job needs a location or the Remote option before you can post it.
- **Skills / Tags** - comma-separated. They help candidates find your job by keyword. After two letters, up to eight of the tags on the site appear under the box, most used first. Press one to add it, or keep typing to add a new tag.

### Step 4 - Preview & Submit

The preview shows the job as candidates will read it, including the description. Review the details, then click **Post Job**. When you edit an existing job, the button reads **Update Job**.

When the site sells featured placement (Pro), this step also shows a checkbox such as "Feature this job: it lists first for 30 days (2 credits)". On a board that charges to post, featuring is part of the price, so the step says "Featured is included with this board" instead, with no extra cost. Editing a job does not show either. See [Your Credit Balance](./10-employer-credit-balance.md#featured-job-upgrades).

## After you submit

- **Moderation on (the default):** you see "Job submitted for review. You'll be notified once it's approved." The job goes live when a moderator approves it.
- **Moderation off:** the job is published straight away and you see "Job posted successfully!" with a link to the listing.

A published job's confirmation also shows when the listing stays live (for example "Your listing stays live until June 12, 2026. After that you can reopen it from your dashboard."). Either way you get a **View my jobs** button and a **Post another job** button.

You get an email when a moderator approves or rejects a job. If the site charges credits and your balance is too short when the moderator approves, the job stays Pending and shows **Awaiting payment** in My Jobs until your balance covers it.

## Edit a job

Open **My Jobs** and click **Edit** on the job. The form opens with the current details. Change what you need and click **Update Job**. A published job stays live while you edit it.

## When a job ends

A job runs until its deadline. By default that is the site's listing length, 30 days unless the board sets its own length. You can pick an earlier deadline in the form, but not a later one.

On sites that end jobs at their deadline (the default on new sites), the job then leaves the job listings. Its page stays up and tells visitors it has expired, so links you shared keep working. Your dashboard shows it as **Expired** with a **Reopen** button, which starts a new listing period with a fresh deadline (the site may charge credits for it). You get a **Job Ending Soon** email 3 days before the deadline. On any site, a job stops taking applications once its deadline has passed. Applications you already received stay as they are, so you can keep reviewing them.

## Close a job early

Use **Close** in **My Jobs** when the role is filled or cancelled. The job leaves the listings and stops taking applications. Every applicant you have not hired or rejected moves to **Closed** and gets one email saying the position is closed. You can reopen the job later, and the closed applications return to their earlier status.

## Use a single-page form instead

If you want the whole form on one screen, use the **Job Form (Single-Page)** block or the `[wcb_job_form_simple]` shortcode. See [Quick Job Form](./08-quick-job-form.md).

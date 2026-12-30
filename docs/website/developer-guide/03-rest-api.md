# REST API Reference

Use the `wcb/v1` REST namespace to read and manage jobs, applications, candidates, employers and companies from your own code or app. Every endpoint class extends `WCB\Api\RestController`, which owns the shared response envelope and the abilities-aware permission helper. All routes below are relative to `/wp-json/wcb/v1`. Free registers 57 routes. A route shown with `PUT` uses WordPress's editable method set, so it also accepts `PATCH` and `POST`. The same 57 routes (81 route and method pairs) are described, with their parameters and response schemas, in the OpenAPI 3.1 file `docs/api/openapi.json` in the plugin repository. It is generated from the live route registrations with `wp eval-file bin/gen-openapi.php`.

## Authentication

Most endpoints require a logged-in WordPress user and a valid
nonce. Use the standard WP REST nonce in headers:

```js
fetch( '/wp-json/wcb/v1/jobs', {
    headers: { 'X-WP-Nonce': wpApiSettings.nonce },
    credentials: 'same-origin'
})
```

For server-to-server calls, generate an application password
(Users -> Profile -> Application Passwords) and use HTTP Basic auth.

A small set of endpoints permit guest access: the read-only jobs, companies, candidates, employers and search endpoints, the candidate and employer registration endpoints, and the apply endpoint. A guest can apply unless **Require login to apply** is on under **Settings > Sign-ups**; then a logged-out request gets `401 wcb_login_required`. A logged-in user must hold the `wcb/apply-jobs` ability. A guest whose `guest_email` belongs to an account gets `409 wcb_guest_has_account` (the client should send them to sign in). A repeat guest application for the same job and email within 24 hours returns the same `200` body and application `id` as the first, so the route never reveals whether an email applied.

On a private community (BuddyNext 1.3.5 or later) the read-only endpoints, the apply endpoint, saving a job, company or resume, a member's saved lists, and AI matches and cover letters need a member the community lets in: a guest gets `401 wcb_login_required`, and a member the community does not let in gets `403`. `/settings/app-config`, sign-in and registration stay open.

Abuse prevention on submission endpoints comes from the anti-spam module: an always-on honeypot field. Some public routes also have hourly per-IP limits. See [Abuse prevention](#abuse-prevention).

## Titles and names are plain text

From 1.8.7, job, company, resume and board titles are plain text in every response, exactly as the person typed them: `QA Tester <3 & more`, not `QA Tester &lt;3 & more`. This covers fields such as `title`, `jobTitle`, `job_title`, `company` and `name`.

Treat them as untrusted text. Write them with `textContent`, or escape them (`esc_html()` in PHP) before you print them as HTML. Never assign them to `innerHTML`. In PHP, `\WCB\Core\Text::title( $post->post_title )` gives the same plain text for your own output. Do not strip tags from the result: that would cut the title at `<`.

The same applies to text people type: cover letters, bios, profile and resume fields, hiring and status notes, text answers to custom fields, company taglines and rejection reasons are plain text, not HTML, and clients must escape them. Send them as plain text too. To store such a value from your own code, use `\WCB\Core\Text::line_to_save()` or `lines_to_save()`: they keep every typed character and store no tags.

## Response envelope

Every endpoint returns either a `WP_REST_Response` (success) or a
`WP_Error` (failure). Success shape varies by endpoint; failure
shape is consistent:

```json
{
    "code": "wcb_invalid_status",
    "message": "Invalid status.",
    "data": { "status": 400 }
}
```

The `wcb_*` prefix on error codes is the plugin's namespace -
addons should mirror this convention with their own prefix. See [Error codes](07-error-codes.md) for every code the Free plugin returns, with its HTTP status and when it fires.

## List responses

List routes return an object, not a bare array: the items under a key named for the resource, plus paging fields.

```json
{
    "jobs": [ ],
    "total": 142,
    "pages": 12,
    "has_more": true
}
```

The key is `jobs` for `GET /jobs` and `GET /employers/{id}/jobs`, `companies` for `GET /companies` and `applications` for the application lists (which add `counts`). `GET /jobs` and `GET /companies` also return `results_label`, an already translated "N jobs found" string. The totals are also sent as the standard `X-WP-Total` and `X-WP-TotalPages` headers on every list route, plus the older `X-WCB-Total` and `X-WCB-TotalPages` pair. Guests get `Cache-Control: public, max-age=300` on `GET /jobs`; signed-in users get `private`.

## Routes by area

### Jobs

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `GET` | `/jobs` | guest OK | List jobs with filters: `search` (alias `s`), `category`, `location`, `type`, `experience`, `tag` (each takes one slug or a comma list, any of), `remote`, `salary_min`, `salary_max`, `board` (alias `board_id`), `company`, `author`, `status` (anything but `publish` needs `wcb/moderate-jobs`), `open` (only jobs taking applications), `sort` (`relevance`, `newest`, `oldest`, `salary`, `closing`), `per_page` (a value above 100 is clamped to 100; unset uses **Jobs Per Page**), `page` |
| `GET` | `/jobs/{id}` | guest OK | Single job (full detail). A closed or expired job still answers, with `accepting_applications: false` and `viewer_can_apply: false`; a pending, draft or rejected one answers 404 to everyone but its owner, moderators and administrators |
| `POST` | `/jobs` | `wcb/post-jobs` | Create a job. Send `featured: true` to ask for featured placement: the job is still created if that charge fails, and the response carries `feature_error`. A 402 `wcb_insufficient_credits` carries `cost`, `balance` and `purchase_url` |
| `PUT` `PATCH` | `/jobs/{id}` | author or company member with `wcb/post-jobs`, or `wcb/manage-settings` | Update a job. Moderators can set `featured` here. `location_custom` on its own replaces the job's locations; sent with `locations` it is added to them. `remote` takes a boolean or `"true"`/`"false"` |
| `DELETE` | `/jobs/{id}` | same as update | Move a job to the trash |
| `POST` | `/jobs/{id}/approve` | moderator | Approve a pending job |
| `POST` | `/jobs/{id}/reject` | moderator | Reject a pending job (requires `reason`) |
| `POST` | `/jobs/{id}/bookmark` | `wcb/bookmark-jobs` (any logged-in member by default) | Toggle a saved job (404 when the job does not exist or is not live); send `bookmarked` (true or false) to set the state instead of flipping it |
| `POST` | `/jobs/{id}/view` | Public | Count one view of the job. The job page calls it from the browser, so a full-page cache still counts views. |
| `POST` | `/jobs/{id}/feature` | job owner | Pay to feature a job. Added by WP Career Board Pro |
| `POST` | `/jobs/{id}/report` | logged-in | Report a published job for moderation. A second report from the same user is ignored |
| `POST` | `/jobs/{id}/resolve-flag` | moderator | Dismiss or unpublish a flagged job |
| `GET` | `/jobs/{id}/applications` | `wcb/view-applications` and the job's author, or `wcb/manage-settings` or `wcb/moderate-jobs` | List applications for a job. `page`, `per_page` (max 100), optional `status`. Returns `counts` (`total`, `by_status`) for the whole job, not just the page. |
| `GET` | `/jobs/{id}/applications/export` | the job's author or `wcb/manage-settings` | Stream the job's applicants as a CSV file. Send the REST nonce as `_wpnonce` when calling from a link. |

Reopening or republishing an expired or closed job is a status
update, not a dedicated route: `PATCH /jobs/{id}` with
`{ "status": "publish" }`, which is what the employer dashboard's
**Reopen** button sends. It gives the job a fresh deadline, charges
a paid board through the `wcb_job_payment` filter, and fires
`wcb_job_republished`.

Every job card returned by `GET /jobs`, `GET /jobs/{id}` and `GET /candidates/{id}/bookmarks` carries viewer-relative fields: `is_bookmarked`, `has_applied`, `application_status` (with `application_status_label` and `application_status_tone` for display), `application_id` (the viewer's own application, or `null`) and `viewer_can_apply`. They are computed per request, so they stay correct for each requester. A guest gets `is_bookmarked: false`, `has_applied: false`, `application_status: null` and `viewer_can_apply: true`, or `viewer_can_apply: false` when **Require login to apply** is on under Settings > Sign-ups. Every job also has `tag_names`, the names of its `tags` in the same order (since 1.8.7). A single company (`GET /employers/{id}`) carries `is_bookmarked` for the signed-in viewer, and `job_count` and `jobs_label` ("3 open positions", empty when there are none) as in the company list (since 1.8.7).

`company_id` is the id to open with `GET /employers/{id}`, or `0` when the company has no page to open. `company` is the job's own company name, else the name of its linked public company.

### Applications

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `POST` | `/jobs/{id}/apply` | guest or `wcb/apply-jobs` | Submit an application. Guests are allowed unless **Require login to apply** is on. You cannot apply to your own job |
| `GET` | `/applications` | `wcb/manage-settings` | Applications across every job, newest first. Optional `job_id` (adds `counts`), `candidate_id`, `status`, `search` (job title, applicant name or email), `trash`, `page`, `per_page` (max 100). |
| `GET` | `/applications/{id}` | the candidate, the job's author, or `wcb/manage-settings` | Single application detail. A trashed application answers the same as a missing one for everyone but `wcb/manage-settings`. The candidate also gets the fields of their list row (job, company, dates, `timeline`, `can_withdraw`) and `withdraw_confirm` (`title`, `message`: what to ask before withdrawing, `null` when it cannot be withdrawn). `job_id` is `0` when the job no longer exists. `resume_file_url` is where a signed-in client downloads the CV, and is empty for anyone who may not open it |
| `DELETE` | `/applications/{id}` | candidate owner or `wcb/manage-settings`; needs `wcb/withdraw-application` and **Allow Withdraw** on (Settings > Applications) | Withdraw: keeps the application as `withdrawn` (409 once it has an outcome) |
| `PUT` | `/applications/{id}/status` | `wcb/view-applications` and the job's author, or `wcb/manage-settings` | Change status (`submitted`, `reviewing`, `shortlisted`, `rejected`, `hired`). Returns `changed` (false for a same-status save) and `notified`; 409 on an application that already has an outcome |
| `GET` | `/candidates/{id}/applications` | that candidate or `wcb/manage-settings` | Candidate's application history, paginated, with `counts` for all of them. `jobId` is `0` when the job no longer exists. Optional `status`: one status, `active` (no outcome yet) or `finished`; anything else answers 400. |
| `PUT` | `/applications/{id}/rating` | same as status | Set a 1-5 rating (0 clears it). Never shown to candidates |
| `GET` `POST` | `/applications/{id}/notes` | same as status | List or add private hiring notes |
| `DELETE` | `/applications/{id}/notes/{note}` | same as status | Delete a note |
| `GET` | `/files/{id}` | file owner, staff, or either side of an application | Download a private resume file. The website uses `?wcb_file=<id>`; the app uses this route |
| `POST` | `/candidates/resume-upload` | `wcb/manage-resume` | Upload a resume file |

### Candidates

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `POST` | `/candidates/register` | guest | Register a new candidate. `sign_in_note` says why the new member is not signed in yet (waiting for approval, say) and is empty when they are; `verification_required` says they must confirm their email first |
| `GET` | `/candidates/{id}` | guest OK | Candidate profile. A private profile answers `404 wcb_not_found` for everyone but the owner and administrators, exactly like a missing user. The `wcb_can_view_candidate_profile` filter can refuse a viewer the same way (Pro uses it for **Single resume visibility**); the candidate, administrators and an employer or company co-owner the candidate applied to always pass. A withdrawn or trashed application does not count |
| `PUT` | `/candidates/{id}` | self or admin | Update profile |
| `GET` | `/candidates/{id}/bookmarks` | self or admin | List saved jobs (read-only - toggle via `POST /jobs/{id}/bookmark`). `page` and `per_page` (max 100); without `per_page` every saved job is sent. An ended job stays in the list: read `status` and `accepting_applications` |
| `GET` | `/candidates/{id}/saved-companies` | self or admin | List saved companies (read-only - toggle via `POST /companies/{id}/bookmark`) |
| `GET` | `/candidates/{id}/saved-resumes` | self or admin | List saved resumes (read-only) |
| `POST` | `/candidates/me/privacy/{action}` | logged-in | Personal data self-service: `export` or `erase` |

### Account sign-in and verification

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `POST` | `/auth/app-password` | guest | Trade a website login for a WordPress Application Password. Send `username` (email or login) and `password`; `app_name` (or `device_name`) and `app_id` are optional, and a repeat sign-in with the same `app_id` replaces the credential instead of adding another. Returns `user_login`, `password`, `app_id` and the same pair again as `app_password` (`username`, `password`), with `no-store` caching. On by default (closed when **App Password Sign-In** is turned off or the app is off); requires HTTPS. A site with two-factor sign-in answers `409 wcb_second_factor`; an account paused for deletion can sign in (to cancel); an account that has not confirmed its email answers `403 wcb_email_unverified` |
| `DELETE` | `/auth/app-password` | logged-in | Revoke the credential making the request (app sign-out). Returns `revoked` (true or false) |
| `POST` | `/auth/verify-email/resend` | guest | Send a new confirmation link to an unconfirmed account (5 an hour per IP) |

### Account

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `GET` | `/account` | logged-in | Read `display_name`, `email` and `email_optout` (the optional emails the member turned off) and `email_choices` (the emails that can be turned off, as `id` and `title`, for `candidate` and `employer`) |
| `PUT` | `/account` | logged-in | Update `display_name`, `email`, `new_password` and `email_optout`. Changing the email or the password needs `current_password` |

### Account deletion

Members can delete their own account from the website or the app. With the password, asking files a WordPress erasure request, marks it confirmed and starts the wait at once; with `method: "email"` ("I don't know my password") it emails the confirmation link and the wait starts when the member opens it. Password tries are counted before they are checked (5 an hour per member) and email links have their own count (3 an hour); over either answers `429`. When the wait starts the member gets one email with the date and a Cancel deletion link to their dashboard settings. The account is paused for the wait (`wcb_account_delete_wait`, default 7 days): it can still sign in and read, every other Career Board change returns `403 wcb_account_paused`, and its jobs, company pages, resumes and profile are hidden. After the wait a background job deletes what the member posted in small steps, then the account. Payment and credit records are kept without the member's name. The account is removed with `wp_delete_user( $user_id, $first_admin_id )`, so WordPress posts, pages and products the member wrote pass to the lowest-ID administrator. Cancel deletion during the wait restores everything and sends the member one email saying so. The password also works while a link is pending. When an erasure request the site owner filed is already confirmed, `method: "email"` answers `409 wcb_delete_request_confirmed` and leaves it alone; the password takes it over and Cancel gives it back as it was. `DELETE /auth/app-password` (sign-out) stays open to a paused member.

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `POST` | `/account/delete` | logged-in | Delete the caller's own account: `{ password }` starts the wait (`scheduled`; `403 wcb_delete_bad_password`, or `403 wcb_delete_no_password` for an account without one); `{ method: "email" }` emails the confirmation link (`pending`). A `confirm` param from older apps is ignored |
| `GET` | `/account/delete` | logged-in | Where it stands |
| `POST` | `/account/delete/cancel` | logged-in | Cancel deletion during the wait; `409` once the deleting has started |

All three answer with `status` (`none`, `pending` until the email is confirmed, `scheduled` while paused, `deleting`), `requested`, `request_id`, `delete_after` (ISO 8601 UTC), `delete_after_label`, `can_cancel` and `message` (the site's own words for the member). `GET /app/config` carries `account_deletion.wait_days` and `account_deletion.notice` for the screen before asking. App builds from before 1.9.1 call `DELETE /me`, `GET /me/deletion` and `DELETE /me/deletion`, which still work and answer the same way.

Administrator accounts (`manage_options`) cannot be deleted through
this route.

### Member safety - Report and block

Members can report and block other members.

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `POST` | `/users/{id}/report` | logged-in | Report a member (`reason` enum: `spam`, `scam`, `fake_profile`, `harassment`, `offensive`; `details` optional) - a second report from the same reporter is ignored |
| `POST` | `/users/{id}/block` | logged-in | Block a member |
| `DELETE` | `/users/{id}/block` | logged-in | Unblock a member |
| `GET` | `/me/blocked` | logged-in | The caller's blocked-members list (batch-loaded, no N+1) |

A block works both ways: neither side sees the other's jobs, companies or resumes, in lists, counts, saved items or on the page itself (404). A company is hidden by its owner, not by a team member. Saves are kept and return after an unblock (companies and saved items since 1.8.7).

A member cannot report or block themself (`wcb_cannot_report_self` /
`wcb_cannot_block_self`, 400). A site owner suspends a member from
the admin Candidates screen bulk action, which fires
`wcb_member_suspended` / `wcb_member_unsuspended` - see the hooks
reference.

### Employers and companies

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `POST` | `/employers/register` | guest | Register a new employer. Same `sign_in_note` and `verification_required` as for candidates |
| `POST` | `/employers` | `wcb/manage-company` | Create a company directly (not self-registration) |
| `GET` | `/employers/{id}` | guest OK | Employer detail, with `logo` and `initials`. `{id}` is the company ID |
| `PUT` | `/employers/{id}` | the company's author with `wcb/manage-company`, or `wcb/manage-settings` | Update an employer profile |
| `GET` | `/employers/{id}/jobs` | guest OK | Employer's job postings. `appCount` and `appLabel` are included only for the company's owner and administrators |
| `GET` | `/employers/{id}/applications` | the company's author or a co-owner, with `wcb/view-applications`, or `wcb/manage-settings` | Applications across the employer's jobs |
| `POST` | `/employers/{id}/logo` | same as update | Upload the company logo (file field `logo`) |
| `GET` | `/employers/{id}/owners` | the company's author or a co-owner, or `wcb/manage-settings` | Everyone who runs the company: `owners` (`id`, `name`, `avatar`, `creator`), creator first |
| `POST` | `/employers/{id}/owners` | the company's author with `wcb/manage-company`, or `wcb/manage-settings` | Add a co-owner: `user_id`. Only Employer accounts (`400 wcb_owner_not_employer`), not someone who already runs it (`409 wcb_owner_exists`), at most 20 (`400 wcb_owner_limit`). Returns the owners |
| `DELETE` | `/employers/{id}/owners/{user_id}` | same as add | Remove a co-owner (`404 wcb_owner_not_found` when they are not one). Returns the owners |
| `GET` | `/employers/{id}/owners/search` | same as add | Employers who can be added: `search` matches a name, or a full email address only. Up to 10 `results` (`id`, `name`, `avatar`), never an email |
| `GET` | `/employers/me/jobs` | `wcb/access-employer-dashboard` | The current employer's own jobs |
| `GET` | `/employers/me/applications` | `wcb/access-employer-dashboard` | Applications across the current employer's jobs |
| `GET` | `/companies` | guest OK | List companies. Filters: `search`, `industry`, `size`, `page`, `per_page` (max 100) |
| `POST` | `/companies/{id}/bookmark` | `wcb/bookmark-jobs` | Toggle a saved company (404 when it does not exist or is not live); send `bookmarked` (true or false) to set the state. `GET /companies` rows carry `is_bookmarked` for the signed-in viewer |
| `POST` | `/companies/{id}/trust` | `wcb/manage-settings` | Set a company's `trust_level` (`verified`, `trusted`, `premium`, or empty to clear) |

There is no `GET /employers` list route. An employer's profile is the same `wcb_company` post type companies use, so a public employer directory is served by `GET /companies`.

### Search and settings

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `GET` | `/search` | guest OK | Unified search across jobs and companies |
| `GET` | `/settings/app-config` | guest OK | Frontend boot config consumed by the Interactivity blocks and the mobile/companion app |

Plugin settings are saved through the admin Settings page (the
WordPress Settings API), not a REST write route.

`GET /settings/app-config` returns the boot config for the blocks and the mobile app, including `feature_toggles` (such as `reporting`, `blocking`, `account_deletion` and the Pro-gated flags; also sent as `features`), `apply_resume_max_mb` (the largest resume file, 1 to 20, 5 when never set), `report_reasons` (what the report routes accept, as `value` and `label`, for `job` and `member`), `time` (`site_timezone`, `gmt_offset`, `server_utc`), a `legal` object (`privacy_policy_url`, `terms_url`, `eula_url`, `community_guidelines_url`, `abuse_contact_email`), branding fields (`accent_color`, `logo_url`, `login_bg_url`, `dark_mode_default`; the first two also as `branding`), the site's own marks for the app header and sign-in in `branding` (since 1.9.1, each empty when unset: `site_icon_url` the Site Icon at 512 px, `logo_light_url` the job board's own logo (Brand) when set, else the theme's Custom Logo, `logo_dark_url` empty with the job board's own logo, else the active theme's dark-mode logo from Reign, BuddyX or BuddyX Pro, filter `wcb_app_dark_logo_url`), `min_app_version` (filter `wcb_min_app_version`), `contract_version` and `app_enabled` (filter `wcb_app_enabled`, defaults to whether Pro is active). When the app is off, `disabled` gives the reason: `code` (`pro_inactive` or `licence_inactive`) and a `message` for the member. The whole payload passes through `wcb_rest_app_config` before it is returned; see the [hooks reference](02-hooks-reference.md). `block_message` (since 1.8.7) is the text to show before a member blocks someone.

### Admin

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `GET` | `/admin/emails/log` | admin | Paginated transactional-email send log |
| `POST` | `/admin/emails/test` | admin | Fire a test send for a named email template |
| `POST` | `/admin/dismiss-banner` | admin | Mark an admin banner dismissed for the current user |
| `GET` `POST` | `/admin/industries` | admin | Read or save the industries list (**Settings > Industries**) |

### Import and setup wizard

| Method | Route | Auth | Purpose |
|---|---|---|---|
| `GET` | `/import/status` | admin | Poll a running import's progress |
| `POST` | `/import/run` | admin | Start or step a content import |
| `POST` | `/wizard/create-pages` | admin | Create the Career Board pages |
| `POST` | `/wizard/settings` | admin | Save any settings-schema key (and WordPress's `users_can_register`) through the same cleaning rules as the Settings screen |
| `POST` | `/wizard/sample-data` | admin | Install demo content |
| `POST` | `/wizard/remove-sample-data` | admin | Remove the demo content |
| `POST` | `/wizard/complete` | admin | Mark the setup wizard finished |

## Repeat reads (ETag)

These `GET` routes send an `ETag`: `/settings/app-config`, `/jobs`, `/jobs/{id}`, `/companies`, `/candidates/{id}/applications` and `/candidates/{id}/bookmarks`. Send it back in `If-None-Match`: when nothing changed for that member, the answer is `304` with no body. To opt your own `wcb/v1` route in, add `'wcb_etag' => true` to its `GET` handler.

## Modifying responses

Career Board responses pass through a `wcb_rest_prepare_*` filter
(see [02-hooks-reference.md](02-hooks-reference.md)) before they
are returned. Check the filter-argument table in the hooks
reference - the signature is not the same for every entity. To add
a custom field to the jobs response:

```php
add_filter( 'wcb_rest_prepare_job', function ( $row, $post ) {
    $row['custom_score'] = my_score_function( $post->ID );
    return $row;
}, 10, 2 );
```

## Adding new routes

The cleanest way is to extend `WCB\Api\RestController`:

```php
namespace MyAddon;

class My_Endpoint extends \WCB\Api\RestController {

    public function register_routes(): void {
        register_rest_route(
            $this->namespace,  // wcb/v1
            '/my-thing/(?P<id>\d+)',
            array(
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => array( $this, 'get_item' ),
                'permission_callback' => function (): bool {
                    return $this->check_ability( 'wcb/post-jobs' );
                },
                'args'                => array(
                    'id' => array(
                        'validate_callback' => static fn( $v ) => is_numeric( $v ),
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );
    }

    public function get_item( \WP_REST_Request $request ): \WP_REST_Response {
        // ... your handler
    }
}

add_action( 'rest_api_init', static function () {
    ( new My_Endpoint() )->register_routes();
});
```

You inherit the response envelope, `current_user_id()`, `permission_error()` (401 or 403) and the abilities-aware `check_ability( $ability )` helper. Pass the ability slug you want to gate on.

## Abuse prevention

Job, application and sign-up submissions are checked by the anti-spam module: an always-on honeypot field. A site that wants a CAPTCHA or a spam service adds one with its own plugin on the same hooks. It hooks `wcb_pre_job_submit`, `wcb_pre_application_submit` and `wcb_pre_registration`, and rejects a spam request before the record is created.

Public routes that cost something also have hourly per-IP limits, answered with `429 wcb_rate_limited`:

| Route | Limit per hour | Change with |
|---|---|---|
| `POST /candidates/register`, `POST /employers/register` | 5 | `wcb_registration_rate_limit` (0 turns it off) |
| `POST /jobs/{id}/apply` as a guest | 10 | - |
| `POST /auth/verify-email/resend` | 5 | - |
| `POST /auth/app-password` | 5 failures per login, 30 failures per IP (successes never count) | `wcb_app_password_max_ip_failures`, `wcb_app_password_max_failures` |

Every limit counts per visitor IP address. By default that is `REMOTE_ADDR`, which behind a proxy or CDN is the proxy's address. Choose the proxy in **Settings > Advanced > Visitor IP address**, or set the `$_SERVER` key in code with `wcb_client_ip_header`. The rightmost address in the header is used (the one your own proxy appended; the client controls everything to its left), and an invalid one falls back to `REMOTE_ADDR`.

Both sign-up routes also run `wcb_pre_registration` and core's `registration_errors` filter before an account is created.

## Job lifecycle fields

Every job payload carries `accepting_applications` (true only while the job is published and its deadline has not passed) and `closes_at` (the moment applications close, or empty). Use these instead of comparing status and dates in the client.

The single job (`GET /wcb/v1/jobs/{id}`) also carries `description_html` (since 1.8.7): the description as the job page shows it, safe HTML with paragraphs, headings and lists, or an empty string. `description` stays the text as stored. It also carries `apply_questions_required` (true when the apply form has a required question, so `POST /wcb/v1/applications` without `custom_fields` answers would get `400 wcb_required_fields`) and `apply_questions`, the questions the web apply form shows (`key`, `type`, `label`, `required`, `placeholder`, `description`, `options`, `prefix`, `suffix`). Send the answers as `custom_fields[<key>]`. Both come from the `wcb_application_form_fields_groups` filter for that job. The job list does not carry them.

The single company (`GET /wcb/v1/employers/{id}`) also carries `description_html` (since 1.8.7): the description as the company page shows it, safe HTML with paragraphs and lists, or an empty string. `description` stays the text as stored. The company list carries neither.

### Times

Every time in a `wcb/v1` response is UTC, sent as ISO 8601 with its offset, for example `2026-11-12T18:29:59+00:00`. This covers every `*_at` field, `deadline` and `closes_at`. A job deadline is the last second of the chosen day in the site's timezone, so `deadline_day` (`Y-m-d`, site timezone) is also sent for date pickers, and `deadline_label` is the localised text. Send a deadline as `Y-m-d` (the day the job closes) or as an ISO 8601 time; the server stores it in UTC. Before 1.8.3 some fields were site-local or had no offset. An expired or closed job still answers `GET /jobs/{id}` and keeps its `/jobs/{slug}/` page; it is simply not accepting applications.

## Application status fields

Every application payload carries `status` (slug), `status_label` (worded for the viewer: candidates see "Not selected" where employers and admins see "Rejected") and `status_tone` (`info`, `warning`, `accent`, `success`, `danger` or `neutral`) so clients show the same words and colours as the site.

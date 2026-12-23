# Content filtering for blocked members

When a member blocks another member, neither of them sees the other's jobs, companies or resumes. You do not need to set anything up.

## What is hidden

If either member has blocked the other, the signed-in member does not see the other's content in:

- The job listings on the Find Jobs page and in the Job Listings block.
- The single job page. It shows a 404 page instead.
- The company list and the single company page.
- Saved jobs and saved companies. The saves are kept and return after an unblock.
- Job alerts, and the job and resume maps (Pro).
- The REST API for all of these, which the mobile app also uses.

It works both ways. It does not matter which member did the blocking.

Visitors who are not signed in are not affected, because they have no block list.

## With BuddyNext

Career Board can share one block list with BuddyNext Pro: a block in the community also counts here, and a block in the Career Board app also counts in the community. This needs a BuddyNext Pro version that supports it. Muting or restricting a member does not change Career Board.

## Settings

There is no setting for this. To remove the effect, the member unblocks the other member from their account. See [Moderation](03-moderation.md#members-blocking-members) for how blocking works.

## Related

- [Moderation](03-moderation.md)
- [Reported jobs](03-moderation.md#reported-jobs-flagged)

---
title: Publish a collection or invite reviewers
description: Choose between public links, indexed publishing and verified-email invitations.
---

Use **Share** for an ordinary link. Use **Publish** for assets you want to distribute publicly with explicit indexing or copy settings. Use an email invitation when access should depend on the recipient's verified address. An invitation to review a collection is separate from [workspace membership](/members).

## Publish selected assets

Open **Publish** in the share dialog. Choose a display name and set the download policy before copying the link. Search engine indexing is optional and is unavailable with a link password. For example, publish a reviewed press kit with downloads enabled and indexing disabled. Allow copying into Studio only if you want signed-in recipients with access to a writable destination to be offered that action.

A published page still depends on the link state and the creator's access. Unpublish or revoke the link when distribution ends. For engagement reporting, see [Share and publish analytics](/share-analytics).

## Invite reviewers by email

Use the share invitation flow and select the required permission.

| Permission | Recipient actions |
| --- | --- |
| View | Open the accessible collection using the matching signed-in, verified address. |
| Comment | Add a comment to the shared page. This discussion is separate from internal workspace file comments. |
| Edit | Also expose supported edits, such as renaming an editable file when the delegated share permissions allow it. |

Configure the application's [mail delivery](/standalone-accounts#smtp-and-host-mail-integration) before sending invitations. Test with a verified account and a different account. The second account should be denied even if it received the link. To report on anonymous link access, use the regular analytics workflow rather than treating invitation emails as visit records.

## Request approval for a specific version

Enable `sharing.client_reviews` in the published Studio config and run the
package migrations. Grant `studio.shares.manage` and
`studio.reviews.request` to the people who should request reviews. Select one
managed file, open **Share**, choose **Request approval** in the invite controls,
enter verified recipient addresses and choose a deadline. Studio creates one
review link per recipient, pinned to the file version selected at that moment.

A signed-in recipient with the matching verified email can comment on the file,
approve that version or request changes. Studio preserves the first decision
on each link. After making changes, send a new request for the new version.
Each link tracks its own decision, even when multiple recipients are invited. In Studio, choose **Compare versions** to see a reviewed image next to the current library version.

A user with `studio.shares.manage` and `studio.reviews.publish` can choose
**Publish approved version** next to an approved review. Studio creates a public
link for that version only, with downloads off by default. A new upload or edit
leaves that link pointing at the approved bytes. Expiry of the review invitation
closes the guest review. A manager can publish an already approved review after
that deadline unless the invitation was revoked or the file is unavailable.
Revoke a published link from **Shared links** when distribution ends.

Review links are for a single asset. Use a browser-previewable format for review,
such as PNG, JPEG, PDF or MP4. Comments attach to the file. Existing ordinary
share and publish links continue to follow their own settings.

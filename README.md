# Better Comments for Nextcloud

Review comments for images, videos and audio files, right in the Nextcloud Viewer.
Requires Nextcloud 33 to 35.

- A button in the bottom right corner of the Viewer opens the review panel
- Comments on video and audio carry the exact position (`01:23`). Click it to jump there
- Markers on the timeline show where the comments are. Click one to jump there and see its comment
- Reply to comments
- Mark comments as done, the panel then shows only the open ones
- Export the comments as a table (CSV) or as markers for DaVinci Resolve (EDL) and Final Cut Pro (FCPXML)
- Approve a file or request changes. A new version of the file starts without a status
- Visitors of public links can comment and decide with just a name
- File owners get a notification about new comments and decisions
- Webhooks: new comments, done or reopened comments and decisions trigger an HTTP POST with JSON

![Review panel next to a video, comments show their position](screenshots/video.jpg)

## Installation

Copy `better_comments.tar.gz` to the server, unpack it into the apps folder and enable the app:

```bash
cd /path/to/nextcloud/apps   # Docker image: custom_apps
tar xzf /path/to/better_comments.tar.gz
chown -R www-data: better_comments
sudo -u www-data php ../occ app:enable better_comments
```

To update, delete the `better_comments` folder, unpack the new version and run `occ upgrade`.
Comments and settings are stored in the database and stay, also if you remove the app.
Decisions are deleted within a day after their file is deleted for good.

## Which files work?

Every image, video and audio file the Nextcloud Viewer can open. This depends on the
browser and on the server's preview providers (HEIC and TIFF need them, for example).
Files the Viewer cannot play, such as AVI, have no button.
Neither have photos that other people added to a shared album in the Photos app.

## Who sees what?

Review comments are regular Nextcloud comments, so they also show up in the sidebar.

| | Reads | Writes | Marks as done | Deletes |
|---|---|---|---|---|
| Accounts with access to the file | all comments | yes | all comments if they may edit the file, otherwise their own | own comments; guest comments if they may edit the file |
| Visitors of a public link | comments made in the review panel | yes, also on read-only links | no, but they see it | no |

Comments written in the regular sidebar stay hidden from public links, and so do replies to them.
Replies belong to a comment and are done together with it. A reply to a done comment opens it again.
If the comment is deleted, its replies stay as comments of their own.
The sidebar shows replies like any other comment, and it does not show which comments are done.
Password protected links require the password first, and file drops never show comments.
Guests are limited to 10 comments and 30 decisions per minute and IP address, and they cannot add comments to
files that already have 1000. Guest names are not verified.

## Export

The panel exports the comments it shows. Check *Show done* to include the done ones. Accounts also export
comments that visitors of public links cannot see, so look through a file before you pass it on.

**CSV** is a table with one row per comment or reply. The language of your browser decides whether semicolons
or commas separate the cells. Excel goes by the region of the operating system: if everything ends up in one
column, use *Data → From Text/CSV*. Where text could start a formula (`=`, `+`, `-` or `@` at the beginning, or
after a comma, semicolon or line break), it gets an apostrophe, so that spreadsheets do not run it.

**EDL** contains markers for DaVinci Resolve, for videos and audio files. In the media pool, right-click the
timeline and choose *Timelines → Import → Timeline Markers from EDL*. Open comments are blue, done ones green.

- The file has to start at the beginning of the timeline, and the timeline at `01:00:00:00`, Resolve's default
- Comments at the same position share a marker, sidebar comments without a time are left out,
  together with their replies
- Markers are accurate to the second. In timelines with 23.976, 29.97 or 59.94 fps without drop frame timecode
  they end up later, by 3.6 seconds per hour

**FCPXML** contains the same markers for Final Cut Pro. Open comments are to-do items, done ones completed
to-do items. Choose *File → Import → XML*. This creates an event with an empty, transparent clip that carries
the markers. Put the playhead where the file starts in your timeline, select the clip and press *Q* to connect
it above the video. The comments are then in the timeline index under *Tags*. Delete the clip when you
are done.

The markers are accurate to the second as long as the file plays at its own speed. Final Cut Pro changes the speed
of some files whose frame rate does not match the timeline, such as 24 fps in a 25 fps timeline. The markers are
then off by about 4 percent.

## Status

Everybody who can comment can also approve the file or request changes. The latest decision counts
and the panel shows who made it and when. There is no list of earlier decisions.
A decision belongs to the version of the file it was made for: when the content changes, the file
has no status until somebody decides again, also after restoring an earlier version. The time of the upload,
the modification time and the size of the file tell versions apart, so renaming or locking it is fine.
Files that change outside of Nextcloud, on an external storage, need a new modification time or size.
Uploads can keep both on purpose. The browser may then still show the old content to somebody who has seen it
before, so a decision is only as trustworthy as the people who may edit the file.

## Notifications

The owner of a file gets a Nextcloud notification when somebody else comments on it, in the
review panel or in the regular sidebar, approves it or requests changes. Accounts that wrote a
comment or replied to it get one about further replies. Opening the file in the Viewer clears its notifications.
For files the Viewer cannot open, dismiss them by hand.

Files in team folders and on external storages have no owner to notify. Use a webhook there.

## Webhooks

*Administration settings → Additional settings → Better Comments* (saved automatically about a
second after typing), or:

```bash
occ config:app:set better_comments webhook_urls --sensitive --value="https://example.com/hook"
```

Separate several URLs with spaces. Comments on media files from the regular sidebar are sent, too.

```json
{
  "event": "comment.created",
  "id": "42",
  "author": "Jane Doe",
  "guest": true,
  "comment": "The logo is cut off",
  "replyTo": null,
  "fileName": "clip.mp4",
  "fileType": "video/mp4",
  "fileUrl": "https://cloud.example.com/f/1234",
  "position": "01:23",
  "positionSeconds": 83,
  "createdAt": "2026-12-29T12:00:00+00:00"
}
```

`replyTo` is the `id` of the comment that a reply belongs to. If that comment has a position, its replies get the same.

`position` and `positionSeconds` are `null` for images and for sidebar comments that do not
start with a time such as `[01:23]`. `fileUrl` needs an account with access to the file.

`comment.done` and `comment.reopened` are sent when somebody marks a comment as done or reopens it.
A reply to a done comment reopens it, too. `author`, `guest` and `createdAt` are about that change,
not about the comment. `commentId` is the `id` from `comment.created`:

```json
{
  "event": "comment.done",
  "id": "5f0c7f6f0b1e4d0f9a3c2b7d8e6a1c94",
  "author": "John Doe",
  "guest": false,
  "commentId": "42",
  "comment": "The logo is cut off",
  "fileName": "clip.mp4",
  "fileType": "video/mp4",
  "fileUrl": "https://cloud.example.com/f/1234",
  "position": "01:23",
  "positionSeconds": 83,
  "createdAt": "2026-12-30T09:00:00+00:00"
}
```

Decisions are sent as `file.approved` or `file.changes_requested`, without `comment`, `replyTo`,
`position` and `positionSeconds`. Check `event` before you use the other fields:

```json
{
  "event": "file.approved",
  "id": "9TqkX2vLr7BnWc4sYd8GmEoPz5HfJa3R",
  "author": "Jane Doe",
  "guest": true,
  "fileName": "clip.mp4",
  "fileType": "video/mp4",
  "fileUrl": "https://cloud.example.com/f/1234",
  "createdAt": "2026-12-29T12:00:00+00:00"
}
```

Guest names are not verified. Keep that in mind before an approval by a guest triggers something
that cannot be undone.

### Signature

Set a secret in the same settings, or:

```bash
occ config:app:set better_comments webhook_secret --sensitive --value="$(openssl rand -hex 32)"
```

Every request then has the header `X-Hub-Signature-256: sha256=<hex>`, the HMAC-SHA256 of the request
body with the secret as key. This is the format GitHub uses, so code for its webhooks works here, too.
Compute it over the body as received, not over parsed and re-encoded JSON:

```js
const { createHmac, timingSafeEqual } = require('node:crypto')

function isGenuine(rawBody, header, secret) {
	const expected = Buffer.from('sha256=' + createHmac('sha256', secret).update(rawBody).digest('hex'))
	const actual = Buffer.from(header ?? '')
	return actual.length === expected.length && timingSafeEqual(actual, expected)
}
```

All addresses share the secret, so every receiver could sign requests to the others.
A new secret applies at once, also to repeated deliveries.
The signature proves that Nextcloud sent the request, not who the guest is.

### Repeated deliveries

Failed deliveries are repeated by the background job after 1, 5, 25 and 125 minutes.
Whatever no longer applies by then is dropped: deleted comments, replaced decisions, or `comment.done`
if the comment was reopened. Edited comments are sent with their current text.
Receivers should use `id` to ignore duplicates.

The first delivery happens while the comment or decision is saved, so receivers should answer quickly.
Nextcloud waits up to 5 seconds for each address and follows one redirect. If an address does not answer in time,
Nextcloud leaves it alone for a minute and sends what it missed later.

Nextcloud blocks requests to local addresses. If your automation server (n8n, for example)
runs in the same network, allow them. This applies to the whole Nextcloud server:

```bash
occ config:system:set allow_local_remote_servers --value=true --type=boolean
```

## Development

```bash
docker compose up -d --wait                       # http://localhost:8088, admin / admin
docker compose exec -u www-data nextcloud php occ app:enable better_comments
python3 tests/e2e.py
node tests/export.js
```

To run another version next to it, start a second project with the same three commands after:

```bash
export COMPOSE_PROJECT_NAME=bc33 PORT=8089 NEXTCLOUD_VERSION=33
```

### Releasing

Set the version in `appinfo/info.xml` and `CHANGELOG.md` and push to `main`. When the tests have passed, GitHub
Actions waits for approval, then signs the package and publishes it on GitHub and in the Nextcloud app store.

This needs an environment `release` in the repository settings, limited to the branch `main` and with a required
reviewer. Create it before you add its secrets: `APP_PRIVATE_KEY`, the private key of the app's certificate,
and `APPSTORE_TOKEN` from <https://apps.nextcloud.com/account/token>.

To build the signed package by hand from the last commit:

```bash
.github/package.sh ~/.nextcloud/certificates/better_comments.key > better_comments.tar.gz
```

## License

AGPL-3.0-or-later

The photos in `screenshots/` are Nextcloud example files, licensed under Creative Commons Attribution.

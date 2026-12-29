# Better Comments for Nextcloud

Review comments for images, videos and audio files, right in the Nextcloud Viewer.
Working title: "Nextcloud Better Comments". Requires Nextcloud 33 to 35.

- A button in the bottom right corner of the Viewer opens the review panel
- Comments on video and audio carry the exact position (`01:23`). Click it to jump there
- Visitors of public links can comment with just a name
- Webhooks: every new comment triggers an HTTP POST with JSON

## Installation

The folder has to be called `better_comments`. There is no build step.

```bash
cd /path/to/nextcloud/apps   # Docker image: custom_apps
git clone https://github.com/j-schmied/nextcloud-better-comments.git better_comments
sudo -u www-data php /path/to/nextcloud/occ app:enable better_comments
```

## Which files work?

Every image, video and audio file the Nextcloud Viewer can open. This depends on the
browser and on the server's preview providers (HEIC and TIFF need them, for example).
Files the Viewer cannot play, such as AVI, have no button.
Neither have photos that other people added to a shared album in the Photos app.

## Who sees what?

Review comments are regular Nextcloud comments, so they also show up in the sidebar.

| | Reads | Writes | Deletes |
|---|---|---|---|
| Accounts with access to the file | all comments | yes | own comments; guest comments if they may edit the file |
| Visitors of a public link | comments made in the review panel | yes, also on read-only links | no |

Comments written in the regular sidebar stay hidden from public links.
Password protected links require the password first, and file drops never show comments.
Guests are limited to 10 comments per minute and IP address. Guest names are not verified.

## Webhooks

*Administration settings → Additional settings → Better Comments*, or:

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
  "fileName": "clip.mp4",
  "fileType": "video/mp4",
  "fileUrl": "https://cloud.example.com/f/1234",
  "position": "01:23",
  "positionSeconds": 83,
  "createdAt": "2026-12-29T12:00:00+00:00"
}
```

`position` and `positionSeconds` are `null` for images and for sidebar comments that do not
start with a time such as `[01:23]`. `fileUrl` needs an account with access to the file.

Failed deliveries are repeated by the background job after 1, 5, 25 and 125 minutes.
Receivers should use `id` to ignore duplicates.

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
```

To run another version next to it, start a second project with the same three commands after:

```bash
export COMPOSE_PROJECT_NAME=bc33 PORT=8089 NEXTCLOUD_VERSION=33
```

## License

AGPL-3.0-or-later

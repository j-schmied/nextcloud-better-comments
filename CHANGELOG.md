# Changelog

## 0.9.0

### Added

- Export comments as markers for Final Cut Pro (FCPXML)

## 0.8.0

### Added

- Export comments as a table (CSV) or as markers for DaVinci Resolve (EDL)

## 0.7.0

### Added

- Webhooks `comment.done` and `comment.reopened`. Receivers that do not check `event` must do so now

## 0.6.0

### Added

- Sign webhooks with a secret, so that receivers can check where they come from

## 0.5.0

### Added

- Markers on the timeline of videos and audio files show where the comments are

## 0.4.0

### Added

- Reply to comments, also as a visitor of a public link. Replies notify the file owner and the accounts in the thread
- Webhooks for comments have the field `replyTo`

## 0.3.0

### Added

- Approve a file or request changes, also as a visitor of a public link. A new version of the file resets the status
- Notifications for the file owner and webhooks (`file.approved`, `file.changes_requested`) about decisions

## 0.2.0

### Added

- Mark comments as done. The panel shows the open ones, done ones on request
- Notify the owner of a file about new comments

### Fixed

- Webhook URLs entered in the administration settings were not saved

## 0.1.0

### Added

- Review panel in the Viewer for images, videos and audio files
- Comments on videos and audio files with their exact position
- Comments by visitors of public links
- Webhooks for new comments

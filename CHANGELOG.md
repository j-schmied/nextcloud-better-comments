# Changelog

## 0.9.1

Update soon if you use public links: a visitor could disable the comments of a file and hide the
notifications of its owner.

### Security

- Comments with invalid text made the comments of a file, and the notifications of its owner, unreadable on SQLite.
  The panel opens such files again. Delete the comment there to repair the sidebar and the activity list, too
- A decision stayed valid if somebody with write access replaced the file and kept its modification time and size
- Public links to a reshared folder showed comments on storages mounted inside, which the link does not include
- Guests could hide that they are guests, or where a link goes, in the regular sidebar
- Guests could make a text look like comments of others in exports for editors and in the tooltips of markers
- Webhook addresses could end up in the log if a delivery could not be queued

### Changed

- Decisions made with earlier versions are no longer shown, because nobody can tell whether the file was replaced
- Guests cannot add comments to files that already have 1000
- Decisions are deleted within a day after their file is deleted for good
- Repeated webhooks contain the current text of a comment
- Webhooks follow one redirect only. If your address redirects more often, enter the final one
- Webhook receivers that do not answer in time are left alone for a minute and delay other requests no longer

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

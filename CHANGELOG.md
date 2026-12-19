# Changelog

All notable changes to `inverge/nexus` are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/) and the project uses
[semantic versioning](https://semver.org/). Earlier releases are in the git tags.

## [1.13.0] — 2026-12-19

### Added — Live Chat
- `$nexus->liveChat()`: `userHash()` / `identity()` for signed-in users, the
  website widget's embed code (`widgetScript()`, every value escaped), and —
  with an API key granted Live Chat server access — `session()`,
  `createThread()` / `direct()`, `thread()`, `events()`, `addMember()` /
  `removeMember()`, `post()` (retry-safe client id), `logout()`, `erase()`.
- `LiveChat\Webhook::verify()` (signature, 5-minute window, replay check).
- Laravel: the `live_chat` config section, the `@nexusLiveChat` Blade
  directive (signed in as the current user; `LiveChatWidget::identifyUsing()`),
  the `nexus.livechat.webhook` middleware and `Nexus::liveChat()`.
- `NEXUS_LIVE_CHAT_ENABLED` switch.

## [1.12.1] — 2026-11-23

### Added — Messaging forwards your end user's IP
- `verifications()->start()` (new `clientIp:`) and `send(messageClass: 'otp')`
  send `X-Client-IP` for the per-IP rate limit. Laravel sets it after
  TrustProxies and carries it into queued jobs and notifications; Symfony uses
  `getClientIp()` and a Messenger stamp; plain PHP falls back to `REMOTE_ADDR`.
  Private / proxy addresses are never sent; `NEXUS_FORWARD_CLIENT_IP=false`
  turns it off.

## [1.12.0] — 2026-11-22

### Changed — Live Activities are delivered asynchronously
- `start` / `update` / `end` are accepted at once (HTTP 202) and delivered in
  the background (timeouts, retries, order per activity). They return
  `{ accepted, jobId, activityId, status }` instead of device counts;
  `job($jobId)` reads the outcome. A repeated start for an activity a user
  already has updates it, so retrying a start is safe.

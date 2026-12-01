# Action buttons and app callbacks (1.7) — design

Status: approved by the user 2026-12-01 ("Validate, then go").
Server contract: gupalo/beeperbz PR #17, merge 0ddbd19, `doc/rich-messages.md` sections "Action buttons" and
"App callbacks" (authoritative). Confirmed with the server session: the markup style form is
`{button primary}` (space), and an empty label drops the button (the server default applies only to
whitespace-only labels), so the client always sends an explicit label.

## Intent

Let apps send alerts with buttons that act (ack, snooze, reply, call the app) instead of opening a URL, and
let apps receive and verify the signed callback beeperbz POSTs when an `app:` button is clicked.

## Goals

- Builders for every action ref the server accepts: `bz:ack`, `bz:snooze:1h`, `bz:snooze:24h`, `bz:reply`,
  `app:<payload>`; usable in JSON messages and in rich markup.
- A framework-agnostic callback verifier (HMAC + timestamp window over the raw body) and a typed DTO for
  the callback body, plus a helper for the reply body.
- The callback secret gets the same redaction guarantees as the token.

## Non-goals

- No HTTP server / PSR-7 / Symfony request integration: the verifier takes strings.
- No `bz:unsnooze` (server-internal), no handling of other callback `type`s beyond rejecting them.
- No CLI changes.

## Decisions

- **Validation (user decision):** `Button::app()` throws `\InvalidArgumentException` when the payload does
  not match `^[A-Za-z0-9._:-]{1,64}$`, because the server silently demotes a bad ref to plain text. Action
  refs are identifiers, not content; CLAUDE.md gets a note that this is the exception to "the client does
  not validate content". The message does not echo the payload.
- **Labels:** each action constructor has a default label (`Ack`, `Snooze 1h`, `Snooze 24h`, `Reply`, the
  payload); a label that is blank after `trim()` is replaced by the default, since the server drops an
  empty one.
- **Markup:** `Button::toMarkup()` renders `[<Markup::escape(label)>](<url or ref>){button}` or
  `{button primary}` / `{button danger}`. Works for link buttons too; the URL is inserted as given.
- **Signature:** `X-Beeper-Signature: v1=<hex hmac_sha256(secret, "v1:<ts>:<raw body>")>`,
  `X-Beeper-Timestamp: <unix seconds>`; compare with `hash_equals`; reject when `|now − ts| > 300`
  (tolerance configurable). Verify before decoding.
- **Body DTO:** strict on the documented fields, ignores unknown extra fields (forward compatible);
  `platform` stays a string.
- **Errors:** `Callback\InvalidCallbackException extends BeeperbzException`; messages name the reason only
  (`invalid signature`, `timestamp outside the allowed window`, `malformed body: <field>`), never the
  secret, signature or body.

## Left to the builder

Internal structure, private helper names, test layout beyond what the plan pins.

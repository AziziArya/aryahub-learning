# Open decisions and spec ambiguities

Recorded per BUILD_INSTRUCTIONS s.58 / platform.txt s.418. Resolved decisions live in ADR-0002/0003/0004.

## Still open
1. **The owner's existing quiz HTML was never provided** (asked several times). The quiz interaction model follows platform.txt s.47-51. Not blocking; send it when convenient.
2. **Design direction review** (platform.txt s.31): the visual language needs the owner's review before the full UI (Wave 3).
3. **Mail deliverability**: password-reset mail uses PHP `mail()`; needs SPF/DKIM on aryahub.ir and a real-host test. The reset page itself (`/reset-password`) is a Wave 3 item.
4. **Resource file upload** is not implemented (links and inline text only); planned for Wave 2.
5. **Unverified on the real host:** PHP 8.4, MariaDB 11.4, `.htaccess` behaviour, trigger privilege (see docs/deployment/README.md).

## Accepted trade-offs (reversible)
- Registration reveals whether an email exists (409); registration is invite-gated.
- Per-account login throttle (10 failures / 15 min) can briefly lock a victim out.
- Revoked device is the only device state that blocks login; "flagged" never blocks.
- `difficulty` is easy|medium|hard; question points are integers.
- Session status is derived from `revoked_at`/`expires_at`.

# Authentication performance

The guest layout loads the small Alpine-only `guest.js` entry, rather than workspace navigation, evidence polling and target-assistance scripts. Logout invalidates the session and redirects directly to `/login`, avoiding an extra `/` request. Hashed build assets can be cached publicly; session-bearing HTML remains private and uncached.

Verify the complete login → dashboard → planning → logout path, including the unauthenticated redirect after logout and cache headers on the guest bundle. Do not infer browser performance from HTTP timings alone.

No database migration or session-store switch is needed. Existing periods, accounts, commitments, evidence and ratings are preserved.

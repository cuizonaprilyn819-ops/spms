# Railway survey authentication performance

The guest layout loads the small Alpine-only `guest.js` entry, rather than workspace navigation, evidence polling and target-assistance scripts. Logout invalidates the session and redirects directly to `/login`, avoiding an extra `/` request. Hashed build assets can be cached publicly; session-bearing HTML remains private and uncached.

For the isolated Railway survey image, copy these files during the image build:

```dockerfile
COPY scripts/deploy/railway-survey/nginx.conf /etc/nginx/sites-enabled/default
COPY scripts/deploy/railway-survey/auth-pool.conf /usr/local/etc/php-fpm.d/zz-spms-auth.conf
RUN nginx -t && php-fpm -tt
```

The normal application pool remains on port 9000. Login, logout, logout recovery and dashboard requests use a separate on-demand pool on 9001, with two workers and a 128 MB per-request limit. Both pools use the same application, session configuration, APP_KEY and private storage. This reserves capacity for short session requests when the main pool handles long AI analysis. It does not remove CSRF, rate limiting, hashing or authorization. Validate worker counts against the service memory limit if respondent concurrency changes.

Before this change, two live sample-account checks measured login POSTs at 0.64–0.66 seconds, logout POSTs at 0.42–0.45 seconds and dashboards at 0.52–0.55 seconds. The reported intermittent two-minute delay was not reproduced. After deployment, verify the complete login → dashboard → planning → logout path, including unauthenticated redirect after logout, and inspect cache headers on the guest bundle. Do not infer browser performance from HTTP timings alone.

No database migration or session-store switch is needed. Existing periods, accounts, commitments, evidence and ratings are preserved.

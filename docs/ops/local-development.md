# Local SPMS application

Start the configured local application from PowerShell in the project folder:

```powershell
.\serve.ps1
```

Open `http://127.0.0.1:8891`. Keep the server process running while using SPMS.
Use `.\serve.ps1 -Port 8892` to select another port.

The launcher checks PHP runtimes on PATH and the standard XAMPP installation,
and starts only with PHP 8.2+ and a working PostgreSQL driver when required.
It enables `pdo_pgsql` for that process only when the driver successfully loads.
To select a runtime explicitly, use:

```powershell
.\serve.ps1 -PhpPath "C:\xampp\php\php.exe"
```

The launcher uses the database configured in the ignored `.env`. It prepares
missing or changed Blade templates at startup and enables PHP OPcache for the
web process when available. Leave time for this first startup before a demo.
Stop the previous launcher with Ctrl+C when idle and run `.\serve.ps1` again
to pick up launcher and worker changes. The launcher does not replace a running server.

## Persistent local PostgreSQL

This workstation stores PostgreSQL under `%LOCALAPPDATA%\SPMS`, outside OneDrive:

- `postgresql17\pgsql`: PostgreSQL runtime.
- `data-postgresql17`: persistent database cluster.
- `postgresql.log`: startup and server log.
- `secrets`: private local setup credentials.

The database listens on `127.0.0.1:55437` with password authentication. When `.env`
points to this runtime, the launcher starts it if needed. Other configured database
hosts are used as configured; the launcher does not install, reset, migrate or seed
them. Database credentials and application login credentials are separate.

The administrator is created during local provisioning. Its password is not stored
in the repository. No campus, office hierarchy or personnel duties are invented.
The [period setup](evaluation-periods.md) adds the eight periods for 2025-2028 with
July-December 2026 initially current. Commitment Planning still requires verified
organizational setup before activation.

Restart the web server after changing `.env`. Back up the database and `storage/app`
together. Do not delete the cluster folder or run `migrate:fresh` to restart the app;
those actions erase records.

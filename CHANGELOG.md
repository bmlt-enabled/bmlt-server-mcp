# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- `php artisan mcp:stats`: summarise the `/mcp` access log without needing `jq`.
  Buckets clients into assistant (real AI user agents), generic (unlabelled
  HTTP clients — apps/harvesters) and bot (self-identifying crawlers/monitors),
  then reports traffic by type, JSON-RPC methods, tools called, top clients and
  IPs by tool call, and genuine assistant usage per day. Options: `--days`,
  `--since`/`--until`, `--limit`, `--all` (include bots), `--json` (for cron /
  email), `--path`. See `docs/operations.md`.

## [0.3.0] - 2026-05-18

### Added
- `search_meetings`: new `radius_km` parameter. When set, takes precedence over
  `radius_miles` and maps to BMLT's `geo_width_km`.
- `/mcp` access log: per-request metadata (caller IP, User-Agent, JSON-RPC
  method, tool name, status, latency) written to a dedicated rotated channel
  at `storage/logs/mcp.log`. Request bodies are omitted by default; set
  `MCP_LOG_BODY=true` to enable for debugging. Cloudflare / LiteSpeed proxy
  headers (`cf-connecting-ip`, `x-forwarded-for`) are honored for the IP
  field. New env vars: `MCP_LOG_CHANNEL`, `MCP_LOG_DAYS`, `MCP_LOG_BODY`.
- `server.json` manifest and `.github/workflows/publish-mcp-registry.yml`
  workflow for automated publication to the
  [MCP Registry](https://github.com/modelcontextprotocol/registry) on tag
  push, using GitHub OIDC (no secrets needed). Namespace:
  `io.github.bmlt-enabled/bmlt-server-mcp`.
- `AGENTS.md` — vendor-neutral guidance for AI coding agents working in the
  repo (project layout, commands, conventions, release process, security
  boundaries).
- `docs/operations.md` — day-to-day operations runbook for deployed
  instances: live log tailing, usage summaries (grep + jq one-liners),
  cache clears, config tweaks, log rotation, endpoint inspection, release
  upgrades, and health checks.
- Documentation now links to the upstream
  [BMLT Semantic OpenAPI document](https://aggregator.bmltenabled.org/main_server/api/v1/openapi-semantic.json)
  from both the README architecture section and the `/reference` page.

### Changed
- `release.yml` workflow now stamps `app/Mcp/Servers/BmltServer.php`'s
  `#[Version]` attribute from the git tag before building the release zip,
  so the version reported to MCP clients on `initialize` can no longer drift
  from the released tag.

### Fixed
- MCP server was reporting `version: 0.1.0` to clients on `initialize` because
  the `#[Version]` attribute on `BmltServer` wasn't bumped during the 0.2.0
  release. The release workflow now stamps it from the tag automatically so
  this can't drift again.

## [0.2.0] - 2026-05-17

### Added
- Public landing page (`/`) rewritten to position the service as the authoritative
  AI-accessible source for Narcotics Anonymous meeting data. Highlights that BMLT
  hosts ~85% of NA meetings worldwide and that the default backend is the BMLT
  aggregator federating every public root server.
- New `/reference` page documenting every MCP tool, parameter types and defaults,
  and the corresponding BMLT Semantic Search API mapping.
- SEO and AI-discoverability:
  - `<title>`, meta description, canonical, OpenGraph, and Twitter card tags.
  - JSON-LD structured data: `WebSite` with `SearchAction`, `SoftwareApplication`,
    and `FAQPage`.
  - Visible FAQ section matching the schema markup.
  - `public/robots.txt` (allow crawl, disallow `POST /mcp`) with sitemap pointer.
  - `public/sitemap.xml` listing `/` and `/reference`.
- Per-client connection snippets on the landing page for Claude Desktop
  (custom connector + config file), Claude Code, ChatGPT / OpenAI Responses API,
  and Cursor / Windsurf / Zed / Cline / Continue.
- GitHub source link in the page header.
- `.gitkeep` files in `storage/{app,framework/...,logs}` and `bootstrap/cache`
  so the directory layout survives File-Manager / zip-extraction deployments
  that drop empty dirs.

### Changed
- `storage/framework/.gitignore` no longer uses a blanket `*` rule; switched to
  the conventional Laravel allow-list (`compiled.php`, `config.php`, …) so child
  `.gitkeep` files remain trackable.
- `storage/app/.gitignore` explicitly preserves `private/` and `public/`.
- Project `.gitignore` un-ignores `storage/logs/` so the directory survives
  contributors with `logs/` in their global gitignore.

## [0.1.0] - 2026-05-11

### Added
- Initial release.
- MCP server over Streamable HTTP at `/mcp` using `laravel/mcp`.
- Six read-only tools: `search_meetings`, `get_meeting`, `list_formats`,
  `list_service_bodies`, `get_server_info`, `list_root_servers`.
- BMLT client with allowlist enforcement for the optional `root_server_url`
  tool argument (SSRF guard).
- Geocoding driver layer: Nominatim (default), Google, and Null.
- Docker compose and Dockerfile for one-command deploys.

[Unreleased]: https://github.com/bmlt-enabled/bmlt-server-mcp/compare/v0.3.0...HEAD
[0.3.0]: https://github.com/bmlt-enabled/bmlt-server-mcp/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/bmlt-enabled/bmlt-server-mcp/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/bmlt-enabled/bmlt-server-mcp/releases/tag/v0.1.0

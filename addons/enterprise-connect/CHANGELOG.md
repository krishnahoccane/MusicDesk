# Changelog — Enterprise Connect

All notable changes to the Enterprise Connect add-on are documented here. This add-on follows
[semantic versioning](https://semver.org). Both `CHANGELOG.md` and `CHANGELOG.txt` ship in every
packaged zip.

## [1.0.0] — unreleased

Initial release — chain-based multi-tier label hierarchy.

### Added
- Add-on scaffold: manifest (`enterprise_connect`, requires core 4.4.1), service provider,
  configuration, enterprise permissions (`enterprise.view/manage/approve/credentials`).
- Initial architecture assessment and phased plan (`docs/ENTERPRISE_CONNECT_INITIAL_ASSESSMENT.md`).

> Further entries are added as each phase lands (identity & root-host detection, connection &
> credentials, white-label, release API & propagation, QC propagation, webhooks, admin UI). No
> entry is written for work that is not yet implemented.

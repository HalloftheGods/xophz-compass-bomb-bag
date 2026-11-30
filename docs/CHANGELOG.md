# Changelog - Xophz Bomb Bag News Drip

All notable changes to this WordPress plugin submodule will be documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [2026-11-29]

### Fixed
- **Schema changes never reached existing sites**: every table in `Xophz_Compass_Bomb_Bag_Activator::activate()` was written as `CREATE TABLE IF NOT EXISTS`, which `dbDelta()` does not parse (it reads "IF" as the table name), so the "automatic database migration" on version change created missing tables but never added new columns to existing ones. Sites installed before `is_suppression` existed (mycompassconsulting.com, the local Docker site) could not create a list ("Failed to create list", unknown column). The statements are now plain `CREATE TABLE`, which `dbDelta()` creates or alters as needed; running it twice reports no database error.

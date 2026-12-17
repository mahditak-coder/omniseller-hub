<?php
/** Upgrade manager: checkpoint, idempotency and the no-downgrade guard. */
require_once __DIR__ . '/bootstrap.php';

global $wpdb;
$original = get_option('osh_db_version');
osh_check('checkpoint matches the schema version', $original === OSH_Upgrades::VERSION, [$original, OSH_Upgrades::VERSION]);
osh_check('ensure(true) succeeds on the current schema', OSH_Upgrades::ensure(true) === true);
osh_check('second ensure(true) is idempotent', OSH_Upgrades::ensure(true) === true);
osh_check('version did not move unexpectedly', get_option('osh_db_version') === OSH_Upgrades::VERSION);
osh_check('no failure marker after a successful run', !get_option('osh_upgrade_failure'));

update_option('osh_db_version', '99.0.0', false);
$refused = OSH_Upgrades::ensure();
osh_check('a newer database is refused', $refused === false);
osh_check('the refusal explains itself', str_contains(OSH_Upgrades::message(), 'جدیدتر'), OSH_Upgrades::message());
osh_check('the future marker is preserved', get_option('osh_db_version') === '99.0.0');

update_option('osh_db_version', $original, false);
osh_check('ensure() succeeds after restoring the checkpoint', OSH_Upgrades::ensure() === true && get_option('osh_db_version') === OSH_Upgrades::VERSION);

// Representative pre-1.9 checkpoint: managed steps preserve data and converge to the new version.
update_option('osh_db_version', '1.6.0', false);
$legacyUpgrade = OSH_Upgrades::ensure();
osh_check('legacy 1.6.0 checkpoint upgrades to the current version', $legacyUpgrade === true && get_option('osh_db_version') === OSH_Upgrades::VERSION && !get_option('osh_upgrade_failure'), [get_option('osh_db_version'), get_option('osh_upgrade_failure')]);
osh_check('legacy upgrade backfill completes', is_array(get_option('osh_last_channel_owner_backfill')) && !get_option('osh_upgrade_failure'));

osh_summary();

#!/usr/bin/env php
<?php
/**
 * TaskScheduler runner — self-contained, single-instance (non-blocking flock).
 *
 * Cron line (run once a minute):
 *   * * * * * /usr/bin/php /path/to/project/vendor/truecastdesign/true/workers/scheduledTaskRunner.php >> /path/to/project/logs/scheduler.log 2>&1
 * 
 * @version 1.1
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
@set_time_limit(240);

define('BP', dirname(__DIR__, 4));

// Prevent overlapping runs: if an earlier cron invocation is still running,
// exit immediately without touching the database or spawning more work.
$lockDir = BP . '/app/data';
if (!is_dir($lockDir)) {
	@mkdir($lockDir, 0755, true);
}
$lockFile = $lockDir . '/.scheduledTaskRunner.lock';
$lockFp = @fopen($lockFile, 'c+');
if ($lockFp === false || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
	if (is_resource($lockFp)) @fclose($lockFp);
	exit(0);
}
@ftruncate($lockFp, 0);
@fwrite($lockFp, (string) getmypid() . "\n");
@fflush($lockFp);
register_shutdown_function(static function () use ($lockFp): void {
	if (is_resource($lockFp)) {
		@flock($lockFp, LOCK_UN);
		@fclose($lockFp);
	}
});

require_once BP . '/vendor/autoload.php';
if (file_exists(BP . '/vendor/truecastdesign/true/src/Exceptions.php')) {
	require_once BP . '/vendor/truecastdesign/true/src/Exceptions.php';
}

$App = new \True\App;
if (file_exists(BP . '/app/config/site.ini')) {
	$App->load('site.ini');
}

// Connect the database the same way the site's init.php does, so tasks can
// use $App->db like any page.
if (file_exists(BP . '/app/config/MySQL.ini')) {
	try {
		$dbConfig = $App->getConfig('MySQL.ini');
		if (is_object($dbConfig) && !empty($dbConfig->driver) && !empty($dbConfig->host) && !empty($dbConfig->database)) {
			$App->db = new \Truecast\Hopper($dbConfig);
		}
	} catch (\Throwable $e) {
		fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] scheduledTaskRunner: database connection failed: ' . $e->getMessage() . PHP_EOL);
	}
}

$dbFile = BP . '/app/data/scheduled-tasks.sqlite';

$App->TaskScheduler = new \True\TaskScheduler($dbFile);
$App->TaskScheduler->passObjects(['App' => $App]);
$App->TaskScheduler->resetStuckTasks(300);

$results = $App->TaskScheduler->runDue();
foreach ($results as $r) {
	$line = '[' . date('Y-m-d H:i:s') . "] task {$r['id']} → {$r['status']}";
	if (!empty($r['error']))  $line .= ' — ' . $r['error'];
	if (!empty($r['reason'])) $line .= ' (' . $r['reason'] . ')';
	echo $line . "\n";
}

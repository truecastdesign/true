#!/usr/bin/env php
<?php
/**
 * TaskQueue runner — single-instance (non-blocking flock).
 * 
 * @version 1.1
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
@set_time_limit(240);

$bp = dirname(__DIR__, 4);
if (!defined('BP')) {
	define('BP', $bp);
}

// Prevent overlapping runs: exit immediately if an earlier invocation is active.
$lockDir = BP . '/app/data';
if (!is_dir($lockDir)) {
	@mkdir($lockDir, 0755, true);
}
$lockFile = $lockDir . '/.taskRunner.lock';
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

if (file_exists(BP . '/init-site.php')) {
	require_once BP . '/init-site.php';
} else {
	require_once BP . '/vendor/autoload.php';
	if (file_exists(BP . '/vendor/truecastdesign/true/src/Exceptions.php')) {
		require_once BP . '/vendor/truecastdesign/true/src/Exceptions.php';
	}
	$App = new \True\App;
	if (file_exists(BP . '/app/config/site.ini')) {
		$App->load('site.ini');
	}
	if (file_exists(BP . '/app/config/MySQL.ini')) {
		try {
			$dbConfig = $App->getConfig('MySQL.ini');
			if (is_object($dbConfig) && !empty($dbConfig->driver) && !empty($dbConfig->host) && !empty($dbConfig->database)) {
				$App->db = new \Truecast\Hopper($dbConfig);
			}
		} catch (\Throwable $e) {
			fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] taskRunner: database connection failed: ' . $e->getMessage() . PHP_EOL);
		}
	}
	$qDb = is_file(BP . '/app/data/tasks.sqlite') ? (BP . '/app/data/tasks.sqlite') : (is_file(BP . '/data/tasks.sqlite') ? (BP . '/data/tasks.sqlite') : (BP . '/app/data/tasks.sqlite'));
	$App->TaskQueue = new \True\TaskQueue($qDb);
	$App->TaskQueue->passObjects(['App' => $App]);
}

if (isset($App->TaskQueue) && is_object($App->TaskQueue)) {
	$App->TaskQueue->runTasks();
}

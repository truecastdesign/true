<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);

$root = dirname(__DIR__, 4);
if (is_file($root . '/init-site.php')) {
	require_once $root . '/init-site.php';
} else {
	define('BP', $root);
	require_once BP . '/vendor/autoload.php';
	$App = new \True\App;
	if (is_file(BP . '/app/config/site.ini')) $App->load('site.ini');
}

if (!isset($App->TaskQueue)) {
	$App->TaskQueue = new \True\TaskQueue(\True\TaskQueue::DEFAULT_DATABASE);
	$App->TaskQueue->passObjects(['App' => $App]);
}
$App->TaskQueue->runTasks();

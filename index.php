<?php
/**
 * Entry point when serving the project root with PHP's built-in server.
 * Serves the frontend dashboard HTML.
 */
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/frontend/index.html');

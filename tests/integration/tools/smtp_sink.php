<?php
/*
	A local SMTP server of the mail tests: it accepts any email and writes every message to a file.
	No authentication, nothing is sent further.

	php smtp_sink.php <folder>

	It listens on a free port of 127.0.0.1 and prints the port in the first line of the output. Every
	message is saved as <folder>/<number>.eml (the DATA lines as received, dot-unstuffed) with its
	envelope in <folder>/<number>.json ({"from": "...", "to": ["..."]}). The server stops when its
	parent process is gone or after two minutes.
*/

list(, $folder) = $argv;

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
	fwrite(STDERR, "Cannot listen: $errstr\n");
	exit(1);
}

$name = stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1) . "\n";
fflush(STDOUT);

$parent  = posix_getppid();
$started = time();
$number  = 0;

while (time() - $started < 120 && posix_getppid() == $parent) {
	$client = @stream_socket_accept($server, 1);
	if ($client) {
		handleClient($client, $folder, $number);
		fclose($client);
	}
}

function handleClient($client, $folder, &$number) {

	fwrite($client, "220 ka-sink ready\r\n");

	$from = '';
	$to   = [];

	while (($line = fgets($client)) !== false) {

		$line    = rtrim($line, "\r\n");
		$command = strtoupper(substr($line, 0, 4));

		if ($command == 'MAIL') {
			$from = getAddress($line);
			$to   = [];
			fwrite($client, "250 ok\r\n");
		} elseif ($command == 'RCPT') {
			$to[] = getAddress($line);
			fwrite($client, "250 ok\r\n");
		} elseif ($command == 'DATA') {
			fwrite($client, "354 end with a dot\r\n");
			$raw = readData($client);
			$number++;
			file_put_contents($folder . '/' . $number . '.eml', $raw);
			file_put_contents($folder . '/' . $number . '.json', json_encode(['from' => $from, 'to' => $to]));
			fwrite($client, "250 queued\r\n");
		} elseif ($command == 'QUIT') {
			fwrite($client, "221 bye\r\n");
			break;
		} elseif ($command == 'EHLO' || $command == 'HELO') {
			fwrite($client, "250 ka-sink\r\n");
		} else {
			fwrite($client, "250 ok\r\n");
		}
	}
}

function readData($client) {

	$raw = '';

	while (($line = fgets($client)) !== false) {
		if ($line == ".\r\n" || $line == ".\n") {
			break;
		}
		if (substr($line, 0, 2) == '..') {
			$line = substr($line, 1);
		}
		$raw .= $line;
	}

	return $raw;
}

function getAddress($line) {

	$address = '';
	if (preg_match('/<([^>]*)>/', $line, $matches)) {
		$address = $matches[1];
	}

	return $address;
}

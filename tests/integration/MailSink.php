<?php

namespace KaExtensionsTests\Integration;

use KaExtensionsTests\MimeMessage;

/**
 * Receives the emails of the mail tests, nothing leaves the machine:
 * - the adaptor 'mail': the emails given to mail() (tools/mail_function.php), as sendmail would get them;
 * - the adaptor 'smtp': a local SMTP server (tools/smtp_sink.php) started as a separate process.
 */
class MailSink {

	// emails of the function mail(): [['to' => ..., 'subject' => ..., 'headers' => ..., 'message' => ..., 'params' => ...], ...]
	protected static $sendmail = [];

	protected $process = null;
	protected $pipes   = [];
	protected $folder  = '';
	protected $port    = 0;

	/*
		Called by Mail\mail() (tools/mail_function.php).
	*/
	public static function addSendmail($to, $subject, $message, $headers, $params) {
		static::$sendmail[] = [
			'to'      => $to,
			'subject' => $subject,
			'headers' => $headers,
			'message' => $message,
			'params'  => $params,
		];
	}

	/*
		Starts the SMTP server, returns its port.
	*/
	public function startSmtp() {

		$this->folder = sys_get_temp_dir() . '/ka_lib_mail_sink_' . getmypid() . '_' . substr(md5(uniqid('', true)), 0, 8);
		mkdir($this->folder, 0777, true);

		$php = getenv('KA_TEST_PHP') ?: PHP_BINARY;

		$this->process = proc_open(
			[$php, __DIR__ . '/tools/smtp_sink.php', $this->folder],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$this->pipes
		);

		stream_set_timeout($this->pipes[1], 10);
		$this->port = (int)trim((string)fgets($this->pipes[1]));
		if (empty($this->port)) {
			$error = stream_get_contents($this->pipes[2]);
			$this->stop();
			throw new \RuntimeException('The SMTP server of the tests did not start: ' . $error);
		}

		return $this->port;
	}

	public function getPort() {
		return $this->port;
	}

	/*
		Stops the SMTP server and removes its files.
	*/
	public function stop() {

		if ($this->process) {
			proc_terminate($this->process);
			foreach ($this->pipes as $pipe) {
				fclose($pipe);
			}
			proc_close($this->process);
			$this->process = null;
		}

		if ($this->folder && is_dir($this->folder)) {
			foreach (glob($this->folder . '/*') as $file) {
				unlink($file);
			}
			rmdir($this->folder);
		}
		$this->folder = '';
	}

	/*
		Returns the received emails of the SMTP server: [['raw' => ..., 'from' => ..., 'to' => [...]], ...].
	*/
	public function getSmtpMessages() {

		$result = [];

		$files = glob($this->folder . '/*.eml');
		natsort($files);

		foreach ($files as $file) {
			$envelope = json_decode(file_get_contents(substr($file, 0, -4) . '.json'), true);
			$result[] = [
				'raw'  => file_get_contents($file),
				'from' => $envelope['from'],
				'to'   => $envelope['to'],
			];
		}

		return $result;
	}

	/*
		Returns the emails of the engine as the receiving side gets them: [['email' => MimeMessage, 'raw' => ..., 'to' => [...]], ...].
		For the adaptor 'mail' the raw email has the headers sendmail gets from PHP (To, Subject) and
		the headers and the body given by the adaptor.
	*/
	public function getMessages($engine) {

		$result = [];

		if ($engine == 'smtp') {
			foreach ($this->getSmtpMessages() as $message) {
				$result[] = [
					'email' => MimeMessage::parse($message['raw']),
					'raw'   => $message['raw'],
					'to'    => $message['to'],
				];
			}

			return $result;
		}

		foreach (static::$sendmail as $message) {
			$raw  = 'To: ' . $message['to'] . "\r\n";
			$raw .= 'Subject: ' . $message['subject'] . "\r\n";
			$raw .= $message['headers'] . "\r\n" . $message['message'];

			$result[] = [
				'email' => MimeMessage::parse($raw),
				'raw'   => $raw,
				'to'    => explode(',', $message['to']),
			];
		}

		return $result;
	}
}

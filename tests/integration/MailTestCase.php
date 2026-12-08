<?php

namespace KaExtensionsTests\Integration;

/*
	Base class of the mail tests: the storefront with the real OpenCart mail adaptors 'mail' and 'smtp'
	(patched by Ka Extensions) and a mail sink instead of a mail server, see MailSink. The deprecated Ka API is
	reported (KA_DEBUG_DEPRECATED with active PHP assertions), so a deprecated call of the library fails a test.
*/
abstract class MailTestCase extends LibraryTestCase {

	// the folder of the test images in the store image folder
	const IMAGE_DIR = 'catalog/ka_lib_mail_test/';

	const FOREIGN_IMAGE = 'https://example.org/image/foreign.png';

	/** @var MailSink */
	protected $sink;

	protected $engine = '';

	/*
		The constructor of the platform class takes any arguments, PHPUnit then does not pass data sets
		to the tests: the data providers of the mail tests need these three.
	*/
	public function __construct($name = null, array $data = [], $dataName = '') {
		parent::__construct($name, $data, $dataName);
	}

	protected function setUp(): void {

		// asserts are not compiled with zend.assertions = -1 (the production value), deprecated calls would pass silently
		if (ini_get('zend.assertions') !== '1') {
			$this->markTestSkipped('PHP assertions are not active: run the group with zend.assertions = 1 (see tests/README.md)');
		}

		$this->rebuildKamodCache();
		$this->bootCatalog();

		$this->sink = new MailSink();
	}

	protected function tearDown(): void {
		if ($this->sink) {
			$this->sink->stop();
		}
		$this->removeTestImages();
	}

	/*
		The storefront uses the mail classes from the kamod cache. The cache is built by a separate admin request.
	*/
	protected function rebuildKamodCache() {
		$php = getenv('KA_TEST_PHP') ?: PHP_BINARY;
		$platform_dir = getenv('KA_TEST_PLATFORM_DIR') ?: dirname(__DIR__) . '/platform';

		$process = proc_open(
			array($php, __DIR__ . '/tools/kamod_rebuild.php', $platform_dir, \KaTesting\Env::getStoreDir()),
			array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
			$pipes
		);
		$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		$this->assertSame(0, proc_close($process), $output);
	}

	/*
		Selects the mail adaptor of the store ('mail' or 'smtp') and the setting 'Enclose images to emails'.
		$debug_deprecated - report the deprecated Ka API (the constant stays defined in the process).
	*/
	protected function prepare($engine, $enclose, $debug_deprecated = true) {

		if ($debug_deprecated) {
			define('KA_DEBUG_DEPRECATED', 1);
		}

		$config = $this->oc->get('config');
		$config->set('ka_extensions_mail_images_are_enclosed', $enclose ? '1' : '0');
		$config->set('config_mail_engine', $engine);
		$config->set('config_mail_parameter', '');

		if ($engine == 'smtp') {
			$config->set('config_mail_smtp_hostname', '127.0.0.1');
			$config->set('config_mail_smtp_username', '');
			$config->set('config_mail_smtp_password', '');
			$config->set('config_mail_smtp_port', $this->sink->startSmtp());
			$config->set('config_mail_smtp_timeout', 5);
		} else {
			require_once(__DIR__ . '/tools/mail_function.php');
		}

		$this->engine = $engine;
	}

	/*
		Returns the OpenCart mail object (the class of the store, with the library kamod child) with the adaptor of the engine.
	*/
	protected function newStockMail() {

		$config = $this->oc->get('config');

		$mail = new \Mail($this->engine);
		$mail->parameter     = $config->get('config_mail_parameter');
		$mail->smtp_hostname = $config->get('config_mail_smtp_hostname');
		$mail->smtp_username = $config->get('config_mail_smtp_username');
		$mail->smtp_password = $config->get('config_mail_smtp_password');
		$mail->smtp_port     = $config->get('config_mail_smtp_port');
		$mail->smtp_timeout  = $config->get('config_mail_smtp_timeout');

		// a failure of the adaptor is an error of the test, not a line of the log
		$mail->setSuppressExceptions(false);

		$mail->setTo('customer@example.com');
		$mail->setFrom('shop@example.com');
		$mail->setSender('Test shop');
		$mail->setSubject('Mail test');

		return $mail;
	}

	/*
		Returns the library object \extension\ka_extensions\Mail.
	*/
	protected function newLibraryMail() {

		$mail = new \extension\ka_extensions\Mail($this->oc->getRegistry());
		$mail->mail->setSuppressExceptions(false);

		return $mail;
	}

	/*
		Returns the file of the store logo (an image of the default store).
	*/
	protected function getLogoFile() {
		$file = realpath(DIR_IMAGE . $this->oc->get('config')->get('config_logo'));
		$this->assertNotFalse($file, 'the store logo');

		return $file;
	}

	protected function getStoreImageUrl($path) {
		$url = $this->oc->get('config')->get('config_url') . 'image/' . $path;

		return $url;
	}

	/*
		Copies the store logo to the test image folder of the store, returns the real path of the copy.
	*/
	protected function addTestImage($name) {

		$dir = DIR_IMAGE . static::IMAGE_DIR;
		if (!is_dir($dir)) {
			mkdir($dir, 0777, true);
		}
		copy($this->getLogoFile(), $dir . $name);

		$result = realpath($dir . $name);

		return $result;
	}

	protected function removeTestImages() {

		if (!defined('DIR_IMAGE')) {
			return;
		}

		$dir = DIR_IMAGE . static::IMAGE_DIR;
		if (is_dir($dir)) {
			foreach (glob($dir . '*') as $file) {
				unlink($file);
			}
			rmdir($dir);
		}
	}

	/*
		Returns the only email received by the engine.
	*/
	protected function getSentMessage() {

		$messages = $this->sink->getMessages($this->engine);
		$this->assertCount(1, $messages, 'emails received by the ' . $this->engine . ' engine');

		return $messages[0];
	}

	/*
		Returns the cid: values of the img src attributes of the html.
	*/
	protected function getCids($html) {
		preg_match_all('/<img[^>]*\ssrc="cid:([^"]+)"/', $html, $matches);

		return $matches[1];
	}

	public function engineProvider() {
		return [
			'mail' => ['mail'],
			'smtp' => ['smtp'],
		];
	}

	public function engineAndSettingProvider() {
		return [
			'mail, enclose images' => ['mail', true],
			'mail, links'          => ['mail', false],
			'smtp, enclose images' => ['smtp', true],
			'smtp, links'          => ['smtp', false],
		];
	}
}

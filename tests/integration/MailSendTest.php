<?php

namespace KaExtensionsTests\Integration;

/**
 * Sending of emails through the OpenCart mail adaptors 'mail' and 'smtp' (the real adaptors with the patches
 * of Ka Extensions; the emails go to a mail sink, see MailSink). The emails are parsed (MimeMessage) and
 * the structure is checked: multipart/related with inline images, the text part, attachments.
 *
 * The setting 'Enclose images to emails' (ka_extensions_mail_images_are_enclosed) embeds the images of the
 * store found in the html part as inline images (cid:); inline images added by addInlineImage() are embedded
 * with any setting; the deprecated Mail::$images is reported by KA_DEBUG_DEPRECATED.
 *
 * @group mail
 */
class MailSendTest extends MailTestCase {

	const LIBRARY_TEMPLATE = 'extension/ka_lib_test/mail/ka_mail_test';
	const CID_TEMPLATE     = 'extension/ka_lib_test/mail/ka_mail_test_cid';
	const TEXT_TEMPLATE    = 'extension/ka_lib_test/mail/ka_mail_test_text_only';

	const STRUCTURE_PLAIN   = 'multipart/mixed(multipart/alternative(text/plain,text/html))';
	const STRUCTURE_RELATED = 'multipart/mixed(multipart/related(multipart/alternative(text/plain,text/html),image/png))';

	protected $temp_files = [];

	protected function tearDown(): void {
		foreach ($this->temp_files as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}

		parent::tearDown();
	}

	protected function addTempFile($name, $content) {

		$dir = sys_get_temp_dir() . '/ka_lib_mail_' . getmypid() . '/';
		if (!is_dir($dir)) {
			mkdir($dir, 0777, true);
		}

		$file = $dir . $name;
		file_put_contents($file, $content);
		$this->temp_files[] = $file;

		return $file;
	}

	protected function getHtml($email) {
		$parts = $email->findParts('text/html');
		$this->assertCount(1, $parts, 'the html part');

		$html = $parts[0]->getBody();

		return $html;
	}

	protected function getText($email) {
		$parts = $email->findParts('text/plain');
		$this->assertCount(1, $parts, 'the text part');

		$text = $parts[0]->getBody();

		return $text;
	}

	protected function assertImagePart($part, $cid, $name, $file) {
		$this->assertSame($cid, urldecode($part->getContentId()), 'Content-ID');
		$this->assertSame('inline', $part->getDisposition());
		$this->assertSame($name, $part->getFilename());
		$this->assertSame($name, $part->getParam('name'));
		$this->assertSame('base64', $part->getHeader('content-transfer-encoding'));
		$this->assertSame(file_get_contents($file), $part->getBody(), 'the image content');
	}

	// --- 1. the library Mail with the logo

	/**
	 * @dataProvider engineProvider
	 */
	public function testLibraryMailEnclosesTheLogo($engine) {
		$this->prepare($engine, true);

		$mail = $this->newLibraryMail();
		$mail->data['message']       = 'Hello';
		$mail->data['foreign_image'] = static::FOREIGN_IMAGE;
		$this->assertTrue($mail->send('', 'customer@example.com', 'Mail test', static::LIBRARY_TEMPLATE));

		$logo = $this->getLogoFile();
		$cid  = \extension\ka_extensions\Mail::generateCid($logo);

		// the logo is passed to the template as a store image url, not through the deprecated Mail::$images
		$this->assertSame($this->getStoreImageUrl($this->oc->get('config')->get('config_logo')), $mail->data['logo']);
		$this->assertEmpty($mail->images);

		$sent  = $this->getSentMessage();
		$email = $sent['email'];

		$this->assertSame(static::STRUCTURE_RELATED, $email->getStructure());
		$this->assertSame(['customer@example.com'], $sent['to']);
		$this->assertSame('Mail test', $email->getDecodedHeader('subject'));
		$this->assertSame('multipart/alternative', $email->getParts()[0]->getParam('type'));

		$html = $this->getHtml($email);
		$this->assertSame([$cid], $this->getCids($html));
		$this->assertMatchesRegularExpression('/^ka-[0-9a-f]{32}\.png$/', $cid);
		$this->assertSame(
			'<html><body><p>Hello</p><img src="cid:' . $cid . '" alt="logo"><img src="' . static::FOREIGN_IMAGE . '" alt="foreign"></body></html>',
			trim($html)
		);
		$this->assertStringNotContainsString($this->getStoreImageUrl('catalog/opencart-logo.png'), $html);

		// the text part is intact
		$this->assertSame('Text part: Hello', $this->getText($email));

		$images = $email->findParts('image/png');
		$this->assertCount(1, $images);
		$this->assertImagePart($images[0], $cid, basename($logo), $logo);
	}

	// --- 2. stock OpenCart Mail with store image urls

	/**
	 * @dataProvider engineProvider
	 */
	public function testStockMailStoreImagesAreEmbeddedOnce($engine) {
		$this->prepare($engine, true);

		$logo = $this->getLogoFile();
		$cart = realpath(DIR_IMAGE . 'catalog/cart.png');
		$logo_cid = \extension\ka_extensions\Mail::generateCid($logo);
		$cart_cid = \extension\ka_extensions\Mail::generateCid($cart);

		$html = '<p>Store <img src="' . $this->getStoreImageUrl('catalog/opencart-logo.png') . '"></p>'
			. '<img src="image/catalog/opencart-logo.png">'
			. '<img src="https://other-host.example/shop/image/catalog/opencart-logo.png">'
			. '<img src="' . $this->getStoreImageUrl('catalog/cart.png') . '">'
			. '<img src="' . static::FOREIGN_IMAGE . '">'
			. '<img src="' . $this->getStoreImageUrl('catalog/missing.png') . '">';

		$mail = $this->newStockMail();
		$mail->setText('Plain text');
		$mail->setHtml($html);
		$mail->send();

		$email = $this->getSentMessage()['email'];

		$this->assertSame('multipart/mixed(multipart/related(multipart/alternative(text/plain,text/html),image/png,image/png))', $email->getStructure());

		$this->assertSame(
			'<p>Store <img src="cid:' . $logo_cid . '"></p>'
			. '<img src="cid:' . $logo_cid . '">'
			. '<img src="cid:' . $logo_cid . '">'
			. '<img src="cid:' . $cart_cid . '">'
			. '<img src="' . static::FOREIGN_IMAGE . '">'
			. '<img src="' . $this->getStoreImageUrl('catalog/missing.png') . '">',
			$this->getHtml($email)
		);
		$this->assertSame('Plain text', $this->getText($email));

		// every file is embedded once
		$images = $email->findParts('image/png');
		$this->assertImagePart($images[0], $logo_cid, basename($logo), $logo);
		$this->assertImagePart($images[1], $cart_cid, 'cart.png', $cart);
	}

	// --- 3. addInlineImage()

	/**
	 * @dataProvider engineAndSettingProvider
	 */
	public function testInlineImageWithAName($engine, $enclose) {
		$this->prepare($engine, $enclose);

		$file = $this->addTestImage('photo.png');
		$cid  = \extension\ka_extensions\Mail::generateCid($file);

		// as ka_messages does: the image and its cid in the template, the same file is also a store url
		$mail = $this->newLibraryMail();
		$this->assertTrue($mail->addInlineImage($file, 'Company photo.png'));
		$mail->data['message']     = 'Hello';
		$mail->data['cid_image']   = 'cid:' . $cid;
		$mail->data['store_image'] = $this->getStoreImageUrl(static::IMAGE_DIR . 'photo.png');
		$mail->send('', 'customer@example.com', 'Mail test', static::CID_TEMPLATE);

		$email = $this->getSentMessage()['email'];

		// the same file is embedded once with any setting, the name of addInlineImage() is kept
		$this->assertSame(static::STRUCTURE_RELATED, $email->getStructure());
		$this->assertImagePart($email->findParts('image/png')[0], $cid, 'Company photo.png', $file);

		$html = $this->getHtml($email);
		if ($enclose) {
			$this->assertSame([$cid, $cid], $this->getCids($html));
		} else {
			$this->assertSame([$cid], $this->getCids($html));
			$this->assertStringContainsString('src="' . $mail->data['store_image'] . '"', $html);
		}
		$this->assertSame('Text part: Hello', $this->getText($email));
	}

	/**
	 * @dataProvider engineProvider
	 */
	public function testInlineImageWithoutAName($engine) {
		$this->prepare($engine, false);

		$file = $this->addTestImage('photo.png');
		$cid  = \extension\ka_extensions\Mail::generateCid($file);

		$mail = $this->newLibraryMail();
		$this->assertTrue($mail->addInlineImage($file));
		$mail->data['message']     = 'Hello';
		$mail->data['cid_image']   = 'cid:' . $cid;
		$mail->data['store_image'] = static::FOREIGN_IMAGE;
		$mail->send('', 'customer@example.com', 'Mail test', static::CID_TEMPLATE);

		$email = $this->getSentMessage()['email'];

		$this->assertSame(static::STRUCTURE_RELATED, $email->getStructure());
		$this->assertImagePart($email->findParts('image/png')[0], $cid, 'photo.png', $file);
	}

	/**
	 * @dataProvider engineProvider
	 */
	public function testInlineImageOfAnotherTypeIsAnAttachment($engine) {
		$this->prepare($engine, true);

		$file = $this->addTempFile('notes.txt', 'Not an image');

		$mail = $this->newLibraryMail();
		$this->assertFalse($mail->addInlineImage($file, 'My notes.txt'));
		$mail->data['message']     = 'Hello';
		$mail->data['cid_image']   = static::FOREIGN_IMAGE;
		$mail->data['store_image'] = static::FOREIGN_IMAGE;
		$mail->send('', 'customer@example.com', 'Mail test', static::CID_TEMPLATE);

		$email = $this->getSentMessage()['email'];

		$this->assertSame('multipart/mixed(multipart/alternative(text/plain,text/html),application/octet-stream)', $email->getStructure());
		$attachment = $email->findParts('application/octet-stream')[0];
		$this->assertSame('attachment', $attachment->getDisposition());
		$this->assertSame('My notes.txt', $attachment->getFilename());
		$this->assertSame('Not an image', $attachment->getBody());
	}

	// --- 4. attachments

	/**
	 * @dataProvider engineAndSettingProvider
	 */
	public function testNamedAttachmentsStayAttachments($engine, $enclose) {
		$this->prepare($engine, $enclose);

		$file1 = $this->addTempFile('report-2026.txt', 'Quarterly report');
		$file2 = $this->addTempFile('plain.txt', 'Plain file');

		$mail = $this->newLibraryMail();
		$mail->addAttachment($file1, 'Quarterly report.txt');
		$mail->addAttachment($file2);
		$mail->data['message']       = 'Hello';
		$mail->data['foreign_image'] = static::FOREIGN_IMAGE;
		$mail->send('', 'customer@example.com', 'Mail test', static::LIBRARY_TEMPLATE);

		$email = $this->getSentMessage()['email'];

		// the logo of the template is embedded with the setting, the attachments follow multipart/related
		if ($enclose) {
			$this->assertSame('multipart/mixed(multipart/related(multipart/alternative(text/plain,text/html),image/png),application/octet-stream,application/octet-stream)', $email->getStructure());
		} else {
			$this->assertSame('multipart/mixed(multipart/alternative(text/plain,text/html),application/octet-stream,application/octet-stream)', $email->getStructure());
		}

		$attachments = $email->findParts('application/octet-stream');
		$this->assertSame('attachment', $attachments[0]->getDisposition());
		$this->assertSame('Quarterly report.txt', $attachments[0]->getFilename());
		$this->assertSame('Quarterly report.txt', $attachments[0]->getParam('name'));
		$this->assertSame('Quarterly report', $attachments[0]->getBody());

		$this->assertSame('attachment', $attachments[1]->getDisposition());
		$this->assertSame('plain.txt', $attachments[1]->getFilename());
		$this->assertSame('Plain file', $attachments[1]->getBody());
	}

	/**
	 * @dataProvider engineProvider
	 */
	public function testStockMailAttachments($engine) {
		$this->prepare($engine, true);

		$file1 = $this->addTempFile('first.txt', 'First');
		$file2 = $this->addTempFile('second.txt', 'Second');
		$file3 = $this->addTempFile('third.txt', 'Third');
		$inline = $this->addTestImage('photo.png');

		$mail = $this->newStockMail();
		$mail->addAttachment($file1);
		$mail->addNamedAttachment($file2, 'Named second.txt');
		$mail->addInlineImage($inline, 'photo.png');
		$mail->addAttachment($file3);
		$mail->setText('Plain text');
		$mail->setHtml('<p><img src="cid:' . \extension\ka_extensions\Mail::generateCid($inline) . '"></p>');
		$mail->send();

		$email = $this->getSentMessage()['email'];

		$this->assertSame('multipart/mixed(multipart/related(multipart/alternative(text/plain,text/html),image/png),application/octet-stream,application/octet-stream,application/octet-stream)', $email->getStructure());

		$names = [];
		foreach ($email->findParts('application/octet-stream') as $attachment) {
			$names[] = $attachment->getFilename() . '=' . $attachment->getBody();
		}
		$this->assertSame(['first.txt=First', 'Named second.txt=Second', 'third.txt=Third'], $names);
	}

	// --- 5. the setting is off

	/**
	 * @dataProvider engineProvider
	 */
	public function testLinksStayWhenTheSettingIsOff($engine) {
		$this->prepare($engine, false);

		$mail = $this->newLibraryMail();
		$mail->data['message']       = 'Hello';
		$mail->data['foreign_image'] = static::FOREIGN_IMAGE;
		$mail->send('', 'customer@example.com', 'Mail test', static::LIBRARY_TEMPLATE);

		$sent  = $this->getSentMessage();
		$email = $sent['email'];

		$logo_url = $this->getStoreImageUrl($this->oc->get('config')->get('config_logo'));

		$this->assertSame(static::STRUCTURE_PLAIN, $email->getStructure());
		$this->assertSame(
			'<html><body><p>Hello</p><img src="' . $logo_url . '" alt="logo"><img src="' . static::FOREIGN_IMAGE . '" alt="foreign"></body></html>',
			trim($this->getHtml($email))
		);
		$this->assertSame('Text part: Hello', $this->getText($email));
		$this->assertEmpty($email->findParts('image/png'));
		$this->assertStringNotContainsStringIgnoringCase('Content-ID', $sent['raw']);
		$this->assertStringNotContainsStringIgnoringCase('multipart/related', $sent['raw']);
	}

	/**
	 * @dataProvider engineProvider
	 */
	public function testStockMailKeepsStoreImageUrlsWhenTheSettingIsOff($engine) {
		$this->prepare($engine, false);

		$html = '<img src="' . $this->getStoreImageUrl('catalog/opencart-logo.png') . '"><img src="image/catalog/cart.png">';

		$mail = $this->newStockMail();
		$mail->setText('Plain text');
		$mail->setHtml($html);
		$mail->send();

		$email = $this->getSentMessage()['email'];

		$this->assertSame(static::STRUCTURE_PLAIN, $email->getStructure());
		$this->assertSame($html, $this->getHtml($email));
		$this->assertSame('Plain text', $this->getText($email));
	}

	// --- 6. an email without html

	/**
	 * @dataProvider engineAndSettingProvider
	 */
	public function testTextOnlyEmailHasNoInlineParts($engine, $enclose) {
		$this->prepare($engine, $enclose);

		$file = $this->addTestImage('photo.png');

		$mail = $this->newStockMail();
		$mail->addInlineImage($file, 'photo.png');
		$mail->setText('Only text');
		$mail->send();

		$sent = $this->getSentMessage();

		$this->assertSame('multipart/mixed(text/plain)', $sent['email']->getStructure());
		$this->assertSame('Only text', $this->getText($sent['email']));
		$this->assertStringNotContainsStringIgnoringCase('multipart/related', $sent['raw']);
		$this->assertStringNotContainsStringIgnoringCase('image/', $sent['raw']);
	}

	/**
	 * @dataProvider engineAndSettingProvider
	 */
	public function testLibraryMailWithATextTemplateOnly($engine, $enclose) {
		$this->prepare($engine, $enclose);

		$mail = $this->newLibraryMail();
		$mail->data['message'] = 'Hello';
		$this->assertTrue($mail->send('', 'customer@example.com', 'Mail test', static::TEXT_TEMPLATE));

		$sent = $this->getSentMessage();

		$this->assertSame('multipart/mixed(text/plain)', $sent['email']->getStructure());
		$this->assertSame('Only text: Hello', $this->getText($sent['email']));
		$this->assertStringNotContainsStringIgnoringCase('Content-ID', $sent['raw']);
	}

	// --- deprecated Mail::$images

	public function testImagesPropertyIsReportedAsDeprecated() {
		$this->prepare('mail', true);

		$mail = $this->newLibraryMail();
		$mail->images = ['cid_image' => static::IMAGE_DIR . 'photo.png'];
		$mail->data['message']     = 'Hello';
		$mail->data['store_image'] = static::FOREIGN_IMAGE;

		$this->expectException(\AssertionError::class);
		$this->expectExceptionMessage('Mail::$images is deprecated');
		$mail->send('', 'customer@example.com', 'Mail test', static::CID_TEMPLATE);
	}

	public function testLibraryMailWithoutImagesIsNotReported() {
		$this->prepare('mail', true);

		$mail = $this->newLibraryMail();
		$mail->data['message']       = 'Hello';
		$mail->data['foreign_image'] = static::FOREIGN_IMAGE;
		$this->assertTrue($mail->send('', 'customer@example.com', 'Mail test', static::LIBRARY_TEMPLATE));
		$this->assertCount(1, $this->sink->getMessages('mail'));
	}

	/**
	 * @dataProvider engineAndSettingProvider
	 */
	public function testImagesPropertyStillWorks($engine, $enclose) {
		// without the debug constant the deprecated property works as before
		$this->prepare($engine, $enclose, false);
		$this->assertFalse(defined('KA_DEBUG_DEPRECATED'));

		$file = $this->addTestImage('photo.png');
		$cid  = \extension\ka_extensions\Mail::generateCid($file);
		$url  = $this->getStoreImageUrl(static::IMAGE_DIR . 'photo.png');

		$mail = $this->newLibraryMail();
		$mail->images = ['cid_image' => static::IMAGE_DIR . 'photo.png'];
		$mail->data['message']     = 'Hello';
		$mail->data['store_image'] = static::FOREIGN_IMAGE;
		$mail->send('', 'customer@example.com', 'Mail test', static::CID_TEMPLATE);

		$this->assertSame($url, $mail->data['cid_image']);
		$this->assertSame(['cid_image' => $url], $mail->data['_images']);

		$email = $this->getSentMessage()['email'];
		$html  = $this->getHtml($email);

		if ($enclose) {
			$this->assertSame(static::STRUCTURE_RELATED, $email->getStructure());
			$this->assertSame([$cid], $this->getCids($html));
			$this->assertImagePart($email->findParts('image/png')[0], $cid, 'photo.png', $file);
		} else {
			$this->assertSame(static::STRUCTURE_PLAIN, $email->getStructure());
			$this->assertStringContainsString('src="' . $url . '"', $html);
		}
	}
}

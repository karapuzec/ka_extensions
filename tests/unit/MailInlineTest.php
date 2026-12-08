<?php

namespace KaExtensionsTests\Unit;

use extension\ka_extensions\ka_extensions\MailInline;
use KaExtensionsTests\MimeMessage;

/**
 * MailInline: image sources of an html part, the local file of an image url, replacing of the images with
 * cid: links (encloseImages) and the structure of the email with inline images (embedImagesToMultiparts).
 * The image folder is a temporary one (DIR_IMAGE of the unit tests).
 *
 * @group mail
 */
class MailInlineTest extends UnitTestCase {

	// a 1x1 png image
	const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	protected $outside_file = '';

	protected function setUp(): void {
		parent::setUp();

		$this->removeDir(DIR_IMAGE);
		mkdir(DIR_IMAGE . 'catalog', 0777, true);

		$this->outside_file = dirname(rtrim(DIR_IMAGE, '/')) . '/ka_lib_unit_outside_secret.png';
		file_put_contents($this->outside_file, base64_decode(static::PNG));
	}

	protected function tearDown(): void {
		$this->removeDir(DIR_IMAGE);
		if (is_file($this->outside_file)) {
			unlink($this->outside_file);
		}
	}

	protected function removeDir($dir) {
		if (!is_dir($dir)) {
			return;
		}
		foreach (scandir($dir) as $name) {
			if ($name == '.' || $name == '..') {
				continue;
			}
			$path = $dir . $name;
			if (is_dir($path) && !is_link($path)) {
				$this->removeDir($path . '/');
			} else {
				unlink($path);
			}
		}
		rmdir($dir);
	}

	/*
		Writes a png file of the image folder, $padding bytes are added to the file (the image stays valid).
	*/
	protected function addImage($name, $padding = 0) {
		$file = DIR_IMAGE . $name;
		if (!is_dir(dirname($file))) {
			mkdir(dirname($file), 0777, true);
		}
		file_put_contents($file, base64_decode(static::PNG) . str_repeat("\0", $padding));

		$result = realpath($file);

		return $result;
	}

	protected function callInline($method, ...$args) {
		$reflection = new \ReflectionMethod(MailInline::class, $method);
		$result     = $reflection->invokeArgs(null, $args);

		return $result;
	}

	// --- isEnabled

	public function testIsEnabledFollowsTheSetting() {
		$config = $this->registry->get('config');

		$this->assertFalse(MailInline::isEnabled(), 'the setting is not set');

		$config->set('ka_extensions_mail_images_are_enclosed', '1');
		$this->assertTrue(MailInline::isEnabled());

		$config->set('ka_extensions_mail_images_are_enclosed', '0');
		$this->assertFalse(MailInline::isEnabled());
	}

	// --- getImageSources

	public function testSourcesAreUniqueWithoutCidAndData() {
		$html = '<p><img src="a.png"> <IMG class="x" SRC=\'b.png\' alt=""> <img src="a.png">'
			. '<img src="cid:abc"><img src="DATA:image/png;base64,AAA"><img src=""><img alt="no src">'
			. "<img\nsrc=\"c.png\"></p>" . '<a href="d.png">link</a><div style="background:url(e.png)"></div>';

		$this->assertSame(['a.png', 'b.png', 'c.png'], $this->callInline('getImageSources', $html));
	}

	public function testSourcesAreReturnedAsWritten() {
		$html = '<img src="https://shop.test/image/a.png?x=1&amp;y=(2)"><img data-src="lazy.png" src="b.png">';

		$this->assertSame(['https://shop.test/image/a.png?x=1&amp;y=(2)', 'b.png'], $this->callInline('getImageSources', $html));
	}

	public function testNoImages() {
		$this->assertSame([], $this->callInline('getImageSources', '<p>Hello</p>'));
		$this->assertSame([], $this->callInline('getImageSources', ''));
	}

	// --- getImageFile

	public function testFileIsFoundByTheImageSegment() {
		$file = $this->addImage('catalog/logo.png');
		$this->addImage('catalog/my logo.png');
		$this->addImage('catalog/демо.png');

		$urls = [
			'http://localhost:8177/image/catalog/logo.png',
			'https://other-host.example/shop/image/catalog/logo.png',
			'image/catalog/logo.png',
			'/image/catalog/logo.png',
			'//cdn.example/image/catalog/logo.png',
			'https://shop.test/image/catalog/logo.png?v=1&amp;w=2#top',
			'https://shop.test/image/catalog/logo.png#top',
		];
		foreach ($urls as $url) {
			$this->assertSame($file, $this->callInline('getImageFile', $url), $url);
		}

		$this->assertSame(realpath(DIR_IMAGE . 'catalog/my logo.png'), $this->callInline('getImageFile', 'https://shop.test/image/catalog/my%20logo.png'));
		$this->assertSame(realpath(DIR_IMAGE . 'catalog/демо.png'), $this->callInline('getImageFile', 'https://shop.test/image/catalog/%D0%B4%D0%B5%D0%BC%D0%BE.png'));
	}

	public function testNextImageSegmentIsTriedWhenTheFirstDoesNotMatch() {
		$file = $this->addImage('catalog/logo.png');

		// the first candidate is cache/image/catalog/logo.png
		$this->assertSame($file, $this->callInline('getImageFile', 'https://shop.test/image/cache/image/catalog/logo.png'));
	}

	public function testSegmentMustStartAfterASlash() {
		$this->addImage('catalog/logo.png');

		$this->assertSame('', $this->callInline('getImageFile', 'https://shop.test/myimage/catalog/logo.png'));
		$this->assertSame('', $this->callInline('getImageFile', 'https://shop.test/images/catalog/logo.png'));
	}

	public function testFileIsNotFound() {
		$this->addImage('catalog/logo.png');

		$urls = [
			'https://example.org/foreign.png',
			'https://example.org/image/catalog/missing.png',
			'https://shop.test/image/catalog/',
			'https://shop.test/image/catalog',
			'https://shop.test/image/',
			'https://shop.test/catalog/logo.png',
			'',
			'http:///',
		];
		foreach ($urls as $url) {
			$this->assertSame('', $this->callInline('getImageFile', $url), $url);
		}
	}

	public function testFileOutsideTheImageFolderIsNotUsed() {
		$name = basename($this->outside_file);

		$this->assertFileExists($this->outside_file);
		$this->assertSame('', $this->callInline('getImageFile', 'https://shop.test/image/../' . $name));
		$this->assertSame('', $this->callInline('getImageFile', 'https://shop.test/image/%2e%2e/' . $name));
		$this->assertSame('', $this->callInline('getImageFile', 'https://shop.test/image/catalog/../../' . $name));

		// a link inside the image folder to a file outside of it
		symlink($this->outside_file, DIR_IMAGE . 'catalog/link.png');
		$this->assertSame('', $this->callInline('getImageFile', 'https://shop.test/image/catalog/link.png'));
	}

	// --- encloseImages

	public function testImagesOfAnyHostAreReplacedWithTheSameCid() {
		$file = $this->addImage('catalog/logo.png');
		$cid  = \extension\ka_extensions\Mail::generateCid($file);

		$html = '<img src="http://localhost:8177/image/catalog/logo.png?v=1" alt="a">'
			. '<img src="https://other-host.example/shop/image/catalog/logo.png">'
			. '<img src="image/catalog/logo.png">'
			. '<img src="https://example.org/foreign.png">'
			. '<img src="https://example.org/image/catalog/missing.png">'
			. '<img src="http://localhost:8177/image/../config.php">'
			. '<img src="cid:abc">'
			. '<img src="data:image/png;base64,AAA">';

		$inline = [];
		$result = MailInline::encloseImages($html, $inline);

		$expected = '<img src="cid:' . $cid . '" alt="a">'
			. '<img src="cid:' . $cid . '">'
			. '<img src="cid:' . $cid . '">'
			. '<img src="https://example.org/foreign.png">'
			. '<img src="https://example.org/image/catalog/missing.png">'
			. '<img src="http://localhost:8177/image/../config.php">'
			. '<img src="cid:abc">'
			. '<img src="data:image/png;base64,AAA">';

		$this->assertSame($expected, $result);
		$this->assertSame([$cid => ['file' => $file, 'mime' => 'image/png', 'name' => 'logo.png']], $inline);
		$this->assertMatchesRegularExpression('/^ka-[0-9a-f]{32}\.png$/', $cid);
	}

	public function testHtmlWithoutImagesIsNotChanged() {
		$inline = [];

		$this->assertSame('<p>Hello <a href="image/catalog/logo.png">link</a></p>', MailInline::encloseImages('<p>Hello <a href="image/catalog/logo.png">link</a></p>', $inline));
		$this->assertSame([], $inline);
	}

	public function testOnlyImgSrcIsReplaced() {
		$this->addImage('catalog/logo.png');
		$this->addImage('catalog/logo2.png');

		$url  = 'https://shop.test/image/catalog/logo.png';
		$html = '<a href="' . $url . '"><img src="' . $url . '"></a><div style="background:url(' . $url . ')"></div>'
			. '<img data-src="image/catalog/logo2.png" src="image/catalog/logo.png">';

		$inline = [];
		$result = MailInline::encloseImages($html, $inline);

		$this->assertSame(1, substr_count($result, '<img src="cid:'));
		$this->assertStringContainsString('<a href="' . $url . '">', $result);
		$this->assertStringContainsString('background:url(' . $url . ')', $result);
		$this->assertStringContainsString('<img data-src="image/catalog/logo2.png" src="cid:', $result);
		$this->assertCount(1, $inline);
	}

	public function testSrcWithSpecialCharactersIsReplaced() {
		$file = $this->addImage('catalog/logo.png');
		$cid  = \extension\ka_extensions\Mail::generateCid($file);

		// the entity stays as written in the attribute, regular expression characters of the url
		$html = '<img src="https://shop.test/image/catalog/logo.png?v=1&amp;w=(2)[3]+4.*$"> <img src=\'image/catalog/logo.png\'>';

		$inline = [];
		$result = MailInline::encloseImages($html, $inline);

		$this->assertSame('<img src="cid:' . $cid . '"> <img src=\'cid:' . $cid . '\'>', $result);
	}

	public function testDifferentFilesGetDifferentCids() {
		$file1 = $this->addImage('catalog/a.png');
		$file2 = $this->addImage('catalog/sub/a.png');

		$inline = [];
		$result = MailInline::encloseImages('<img src="image/catalog/a.png"><img src="image/catalog/sub/a.png">', $inline);

		$files = [];
		foreach ($inline as $cid => $image) {
			$files[$cid] = $image['file'];
		}

		$this->assertSame([
			\extension\ka_extensions\Mail::generateCid($file1) => $file1,
			\extension\ka_extensions\Mail::generateCid($file2) => $file2,
		], $files);
		$this->assertSame(2, preg_match_all('/cid:ka-[0-9a-f]{32}\.png/', $result));
	}

	public function testNotAnImageOrNotAllowedTypeStays() {
		file_put_contents(DIR_IMAGE . 'catalog/fake.png', 'this is not an image');
		file_put_contents(DIR_IMAGE . 'catalog/vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
		file_put_contents(DIR_IMAGE . 'catalog/script.php', '<?php echo 1;');

		$html = '<img src="image/catalog/fake.png"><img src="image/catalog/vector.svg"><img src="image/catalog/script.php">';
		if (function_exists('imagebmp')) {
			imagebmp(imagecreatetruecolor(1, 1), DIR_IMAGE . 'catalog/picture.bmp');
			$html .= '<img src="image/catalog/picture.bmp">';
		}

		$inline = [];
		$result = MailInline::encloseImages($html, $inline);

		$this->assertSame($html, $result);
		$this->assertSame([], $inline);
	}

	public function testAllowedTypes() {
		if (!function_exists('imagegif') || !function_exists('imagejpeg') || !function_exists('imagewebp')) {
			$this->markTestSkipped('The GD extension with gif, jpeg and webp is required');
		}

		$image = imagecreatetruecolor(2, 2);
		imagegif($image, DIR_IMAGE . 'catalog/a.gif');
		imagejpeg($image, DIR_IMAGE . 'catalog/a.jpg');
		imagewebp($image, DIR_IMAGE . 'catalog/a.webp');
		$this->addImage('catalog/a.png');

		$inline = [];
		$html   = '<img src="image/catalog/a.gif"><img src="image/catalog/a.jpg"><img src="image/catalog/a.webp"><img src="image/catalog/a.png">';
		$result = MailInline::encloseImages($html, $inline);

		$this->assertSame(4, substr_count($result, 'src="cid:'));
		$this->assertSame(['image/gif', 'image/jpeg', 'image/webp', 'image/png'], array_column(array_values($inline), 'mime'));
	}

	public function testImagesOverTheSizeLimitStay() {
		// the limit is 5 MB for all images of the email
		$this->addImage('catalog/big.png', 6 * 1024 * 1024);
		$this->addImage('catalog/first.png', 3 * 1024 * 1024);
		$this->addImage('catalog/second.png', 3 * 1024 * 1024);
		$this->addImage('catalog/small.png');

		$inline = [];
		$result = MailInline::encloseImages(
			'<img src="image/catalog/big.png"><img src="image/catalog/first.png"><img src="image/catalog/second.png"><img src="image/catalog/small.png">',
			$inline
		);

		$this->assertStringContainsString('<img src="image/catalog/big.png">', $result);
		$this->assertStringNotContainsString('image/catalog/first.png', $result);
		$this->assertStringContainsString('<img src="image/catalog/second.png">', $result);
		$this->assertStringNotContainsString('image/catalog/small.png', $result);
		$this->assertSame(['first.png', 'small.png'], array_column(array_values($inline), 'name'));
	}

	public function testExistingInlineImagesCountForTheSizeLimit() {
		$existing = $this->addImage('catalog/existing.png', 4 * 1024 * 1024);
		$this->addImage('catalog/new.png', 2 * 1024 * 1024);

		$inline = [
			'ka-existing.png' => ['file' => $existing, 'mime' => 'image/png', 'name' => 'existing.png'],
			'ka-gone.png'     => ['file' => DIR_IMAGE . 'catalog/gone.png', 'mime' => 'image/png', 'name' => 'gone.png'],
		];
		$result = MailInline::encloseImages('<img src="image/catalog/new.png">', $inline);

		$this->assertSame('<img src="image/catalog/new.png">', $result);
		$this->assertCount(2, $inline);
	}

	public function testImageAddedBeforeIsEmbeddedOnce() {
		// the image is 4 MB, the same file is not counted twice
		$file = $this->addImage('catalog/existing.png', 4 * 1024 * 1024);
		$cid  = \extension\ka_extensions\Mail::generateCid($file);

		$inline = [$cid => ['file' => $file, 'mime' => 'image/png', 'name' => 'my-name.png']];
		$result = MailInline::encloseImages('<img src="image/catalog/existing.png">', $inline);

		$this->assertSame('<img src="cid:' . $cid . '">', $result);
		$this->assertCount(1, $inline);
		$this->assertSame('my-name.png', $inline[$cid]['name'], 'the name given by addInlineImage() is kept');
	}

	// --- embedImagesToMultiparts

	/*
		Builds an email like the OpenCart mail adaptors do before the attachments: multipart/mixed with
		multipart/alternative of the text and html parts. Returns [the message, the boundary].
	*/
	protected function buildMessage($eol, $text, $html) {
		$boundary = '----=_NextPart_test';

		$message  = '--' . $boundary . $eol;
		$message .= 'Content-Type: multipart/alternative; boundary="' . $boundary . '_alt"' . $eol . $eol;
		$message .= '--' . $boundary . '_alt' . $eol;
		$message .= 'Content-Type: text/plain; charset="utf-8"' . $eol;
		$message .= 'Content-Transfer-Encoding: base64' . $eol . $eol;
		$message .= chunk_split(base64_encode($text)) . $eol;
		$message .= '--' . $boundary . '_alt' . $eol;
		$message .= 'Content-Type: text/html; charset="utf-8"' . $eol;
		$message .= 'Content-Transfer-Encoding: base64' . $eol . $eol;
		$message .= chunk_split(base64_encode($html)) . $eol;
		$message .= '--' . $boundary . '_alt--' . $eol;

		return [$message, $boundary];
	}

	/*
		The email as the adaptor finishes it: the attachments and the closing boundary after the embedded images.
	*/
	protected function finishMessage($message, $boundary, $eol, $with_attachment) {
		if ($with_attachment) {
			$message .= '--' . $boundary . $eol;
			$message .= 'Content-Type: application/octet-stream; name="a.txt"' . $eol;
			$message .= 'Content-Transfer-Encoding: base64' . $eol;
			$message .= 'Content-Disposition: attachment; filename="a.txt"' . $eol . $eol;
			$message .= chunk_split(base64_encode('attachment')) . $eol;
		}

		$message .= '--' . $boundary . '--' . $eol;

		return $message;
	}

	public function eolProvider() {
		return [
			'crlf' => ["\r\n"],
			'lf'   => ["\n"],
		];
	}

	/**
	 * @dataProvider eolProvider
	 */
	public function testEmbeddedImageStructure($eol) {
		$file = $this->addImage('catalog/logo.png');
		$cid  = \extension\ka_extensions\Mail::generateCid($file);

		list($message, $boundary) = $this->buildMessage($eol, 'Text part', '<p>Html part <img src="cid:' . $cid . '"></p>');
		$inline = [$cid => ['file' => $file, 'mime' => 'image/png', 'name' => 'My logo.png']];

		$message = MailInline::embedImagesToMultiparts($message, $boundary, $inline);
		$message = $this->finishMessage($message, $boundary, $eol, true);

		$email = MimeMessage::parse('Content-Type: multipart/mixed; boundary="' . $boundary . '"' . $eol . $eol . $message);

		$this->assertSame('multipart/mixed(multipart/related(multipart/alternative(text/plain,text/html),image/png),application/octet-stream)', $email->getStructure());

		$related = $email->getParts()[0];
		$this->assertSame('multipart/alternative', $related->getParam('type'));

		$alternative = $related->getParts()[0];
		$this->assertSame('Text part', $alternative->getParts()[0]->getBody());
		$this->assertSame('<p>Html part <img src="cid:' . $cid . '"></p>', $alternative->getParts()[1]->getBody());

		$image = $related->getParts()[1];
		$this->assertSame($cid, urldecode($image->getContentId()));
		$this->assertSame('inline', $image->getDisposition());
		$this->assertSame('My logo.png', $image->getFilename());
		$this->assertSame('My logo.png', $image->getParam('name'));
		$this->assertSame('base64', $image->getHeader('content-transfer-encoding'));
		$this->assertSame(file_get_contents($file), $image->getBody());

		// the attachment stays a regular part of multipart/mixed
		$attachment = $email->getParts()[1];
		$this->assertSame('attachment', $attachment->getDisposition());
		$this->assertSame('attachment', $attachment->getBody());

		// the line ending of the message is kept
		if ($eol == "\r\n") {
			$this->assertSame(0, preg_match('/(?<!\r)\n/', $message), 'no bare LF in a CRLF message');
		} else {
			// chunk_split() of the adaptors always uses CRLF, the lines added by MailInline use the line ending of the message
			$this->assertStringContainsString("_rel\n", $message);
			$this->assertStringNotContainsString("_rel\r\n", $message);
		}
	}

	public function testSeveralImagesAndSkippedOnes() {
		$file1 = $this->addImage('catalog/a.png');
		$file2 = $this->addImage('catalog/b.png');

		list($message, $boundary) = $this->buildMessage("\r\n", 'Text', '<p>Html</p>');
		$inline = [
			'cid-a.png'    => ['file' => $file1, 'mime' => 'image/png', 'name' => 'a.png'],
			'cid-gone.png' => ['file' => DIR_IMAGE . 'catalog/gone.png', 'mime' => 'image/png', 'name' => 'gone.png'],
			'cid-nomime'   => ['file' => $file1, 'name' => 'nomime.png'],
			'cid-b.png'    => ['file' => $file2, 'mime' => 'image/png'],
		];

		$message = MailInline::embedImagesToMultiparts($message, $boundary, $inline);
		$message = $this->finishMessage($message, $boundary, "\r\n", false);
		$email   = MimeMessage::parse('Content-Type: multipart/mixed; boundary="' . $boundary . '"' . "\r\n\r\n" . $message);

		$this->assertSame('multipart/mixed(multipart/related(multipart/alternative(text/plain,text/html),image/png,image/png))', $email->getStructure());

		$images = $email->findParts('image/png');
		$this->assertSame('cid-a.png', $images[0]->getContentId());
		$this->assertSame('a.png', $images[0]->getFilename());
		$this->assertSame('cid-b.png', $images[1]->getContentId());
		$this->assertSame('cid-b.png', $images[1]->getFilename(), 'the content id is used when the name is missing');
	}

	public function testUnknownStructureIsNotChanged() {
		$file = $this->addImage('catalog/a.png');
		$inline = ['cid-a.png' => ['file' => $file, 'mime' => 'image/png', 'name' => 'a.png']];

		$this->assertSame('Content-Type: text/plain' . "\r\n\r\n" . 'Text', MailInline::embedImagesToMultiparts('Content-Type: text/plain' . "\r\n\r\n" . 'Text', 'B', $inline));
		$this->assertSame('--other' . "\r\n" . 'Text', MailInline::embedImagesToMultiparts('--other' . "\r\n" . 'Text', 'B', $inline));
	}
}

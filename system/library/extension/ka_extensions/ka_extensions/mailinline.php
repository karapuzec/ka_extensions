<?php
/*
	$Project$
	$Author$

	$Version$ ($Revision$)
*/

namespace extension\ka_extensions\ka_extensions;

/**
	Builds multipart/related for inline images of an email. It is called by the OpenCart mail adaptors
	patched by the library (ka_extensions/system/library/mail/mail.php.xml and smtp.php.xml) only when
	the email has an html part and inline images added by Mail::addInlineImage().

	@internal
*/
class MailInline {

	/*
		Wraps the first part of an OpenCart email (multipart/alternative of the text and html parts)
		into multipart/related and appends the inline images to it.

		$message     - the email body built by the adaptor before the attachments
		$boundary    - the boundary of the top multipart/mixed part
		$inline      - [<content id> => ['file' => <file>, 'mime' => <mime type>, 'name' => <file name>]] inline images

		The line ending of the message is kept ("\r\n" or "\n"). An unknown structure of the message
		is returned unchanged.
	*/
	public static function embedImagesToMultiparts($message, $boundary, $inline) {

		$head = '--' . $boundary;
		if (strpos($message, $head) !== 0) {
			return $message;
		}

		$eol = (substr($message, strlen($head), 2) == "\r\n") ? "\r\n" : "\n";
		$head .= $eol;

		$related = $boundary . '_rel';

		$result  = $head;
		$result .= 'Content-Type: multipart/related; type="multipart/alternative"; boundary="' . $related . '"' . $eol . $eol;
		$result .= '--' . $related . $eol;
		$result .= substr($message, strlen($head));

		foreach ($inline as $cid => $image) {
			if (empty($image['mime']) || empty($image['file']) || !is_file($image['file'])) {
				continue;
			}

			$name = !empty($image['name']) ? $image['name'] : $cid;

			$content = file_get_contents($image['file']);
			if ($content === false) {
				continue;
			}

			$result .= '--' . $related . $eol;
			$result .= 'Content-Type: ' . $image['mime'] . '; name="' . $name . '"' . $eol;
			$result .= 'Content-Transfer-Encoding: base64' . $eol;
			$result .= 'Content-Disposition: inline; filename="' . $name . '"' . $eol;
			$result .= 'Content-ID: <' . urlencode($cid) . '>' . $eol . $eol;
			$result .= chunk_split(base64_encode($content), 76, $eol);
		}

		$result .= '--' . $related . '--' . $eol;

		return $result;
	}

	/*
		Returns true when the setting 'Enclose images to emails' (ka_extensions_mail_images_are_enclosed)
		is on: the store images in the html part of an email are embedded into the email.
	*/
	public static function isEnabled() {
		$config = \KaGlobal::getRegistry()->get('config');

		return (bool)$config->get('ka_extensions_mail_images_are_enclosed');
	}

	/*
		Replaces <img src="..."> of the html part with cid: links and adds the image files to the inline
		images. All images are checked regardless of the host: the source file is looked for in the store
		image directory by the 'image/' segment of the URL path. Images whose file is not found, and src
		starting with 'cid:' or 'data:', are left as they are.
		The same file is embedded once, images over 5 MB in total are left as URLs.

		$inline_images - [<content id> => ['file' => <file>, 'mime' => <mime type>, 'name' => <file name>]]
	*/
	public static function encloseImages($html, &$inline_images) {

		$size = 0;
		foreach ($inline_images as $image) {
			if (!empty($image['file']) && is_file($image['file'])) {
				$size += filesize($image['file']);
			}
		}

		$enclose = function ($matches) use (&$inline_images, &$size) {

			$src = html_entity_decode($matches[3], ENT_QUOTES, 'UTF-8');
			if (stripos($src, 'cid:') === 0 || stripos($src, 'data:') === 0) {
				return $matches[0];
			}

			$src  = preg_replace('/[?#].*$/', '', $src);
			$path = parse_url($src, PHP_URL_PATH);
			if (!is_string($path)) {
				return $matches[0];
			}
			$path = urldecode($path);

			// candidates: the path after every 'image/' segment (at the path start or right after '/')
			$image_dir = realpath(DIR_IMAGE);
			$offset    = 0;
			while ($image_dir !== false && ($pos = strpos($path, 'image/', $offset)) !== false) {
				$offset = $pos + strlen('image/');
				if ($pos > 0 && $path[$pos - 1] !== '/') {
					continue;
				}

				$file = DIR_IMAGE . substr($path, $offset);
				$real = realpath($file);
				if ($real === false || !is_file($real) || strpos($real, $image_dir . DIRECTORY_SEPARATOR) !== 0) {
					continue;
				}

				$cid = \extension\ka_extensions\Mail::generateCid($file);
				if (!isset($inline_images[$cid])) {
					$info = @getimagesize($file);
					$mime = !empty($info['mime']) ? $info['mime'] : '';
					if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
						return $matches[0];
					}

					if ($size + filesize($file) > 5 * 1024 * 1024) {
						return $matches[0];
					}
					$size += filesize($file);

					$inline_images[$cid] = [
						'file' => $file,
						'mime' => $mime,
						'name' => basename($file),
					];
				}

				return $matches[1] . 'cid:' . $cid . $matches[2];
			}

			return $matches[0];
		};

		return preg_replace_callback('#(<img\b[^>]*?\ssrc\s*=\s*(["\']))(.*?)\2#is', $enclose, $html);
	}
}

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
		Replaces the store image URLs in <img src="..."> of the html part with cid: links and adds the
		image files to the inline images. Only URLs of the store image directory are replaced: a URL of
		any store (config_url, config_ssl, the url and ssl of the store table) followed by 'image/'.
		The same file is embedded once, images over 5 MB in total are left as URLs.

		$inline_images - [<content id> => ['file' => <file>, 'mime' => <mime type>, 'name' => <file name>]]
	*/
	public static function encloseImages($html, &$inline_images) {

		$registry = \KaGlobal::getRegistry();
		$config   = $registry->get('config');

		$urls = [$config->get('config_url'), $config->get('config_ssl')];

		$query = $registry->get('db')->query("SELECT `url`, `ssl` FROM `" . DB_PREFIX . "store`");
		foreach ($query->rows as $store) {
			$urls[] = $store['url'];
			$urls[] = $store['ssl'];
		}

		$prefixes = [];
		foreach ($urls as $url) {
			$url = rtrim(preg_replace('#^https?://#i', '', trim((string)$url)), '/') . '/';
			$prefixes['http://' . $url . 'image/']  = true;
			$prefixes['https://' . $url . 'image/'] = true;
		}

		$size = 0;
		foreach ($inline_images as $image) {
			if (!empty($image['file']) && is_file($image['file'])) {
				$size += filesize($image['file']);
			}
		}

		$enclose = function ($matches) use ($prefixes, &$inline_images, &$size) {

			$src = html_entity_decode($matches[3], ENT_QUOTES, 'UTF-8');

			foreach (array_keys($prefixes) as $prefix) {
				if (stripos($src, $prefix) !== 0) {
					continue;
				}

				$path = substr($src, strlen($prefix));
				$path = preg_replace('/[?#].*$/', '', $path);
				$path = urldecode($path);

				$file = DIR_IMAGE . $path;
				$real = realpath($file);
				if ($real === false || strpos($real, realpath(DIR_IMAGE) . DIRECTORY_SEPARATOR) !== 0) {
					return $matches[0];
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

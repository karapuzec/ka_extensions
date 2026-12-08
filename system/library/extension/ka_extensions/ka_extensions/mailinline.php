<?php
/*
	$Project$
	$Author$

	$Version$ ($Revision$)
*/

namespace extension\ka_extensions\ka_extensions;

/**
	Embeds the inline images added by Mail::addInlineImage() into an email. It is called by the OpenCart mail
	adaptors patched by the library (ka_extensions/system/library/mail/mail.php.xml and smtp.php.xml) before
	the attachments of the email, only when the email has inline images.

	@internal
*/
class MailInline {

	/*
		Embeds the inline images into the email body built by the adaptor.

		An email with an html part (multipart/alternative) gets a multipart/related part: the text and html
		parts and the inline images are inside it. An email without an html part gets the inline images as
		inline image/* parts of the top multipart/mixed, after the text part. An unknown structure of the
		message gets the inline images as parts of multipart/mixed too, so they are not lost.

		$message  - the email body built by the adaptor before the attachments
		$boundary - the boundary of the top multipart/mixed part
		$inline   - [<content id> => ['file' => <file>, 'mime' => <mime type>, 'name' => <file name>]] inline images

		The line ending of the message is kept ("\r\n" or "\n").
	*/
	public static function embedImagesToMultiparts($message, $boundary, $inline) {

		$head = '--' . $boundary;

		// the line ending of the delimiter of the first part
		if (strpos($message, $head) === 0 && substr($message, strlen($head), 2) == "\r\n") {
			$eol = "\r\n";
		} elseif (strpos($message, $head) === 0 && substr($message, strlen($head), 1) == "\n") {
			$eol = "\n";
		} else {
			$eol = PHP_EOL;
		}

		$related_parts = '';
		$mixed_parts   = '';
		foreach ($inline as $cid => $image) {
			$image_part = static::buildImagePart($cid, $image, $eol);
			if ($image_part === '') {
				continue;
			}
			$related_parts .= '--' . $boundary . '_rel' . $eol . $image_part;
			$mixed_parts   .= '--' . $boundary . $eol . $image_part;
		}

		// nothing to embed (e.g. the image files do not exist)
		if ($mixed_parts === '') {
			return $message;
		}

		$alternative = $head . $eol . 'Content-Type: multipart/alternative;';

		if (strpos($message, $alternative) === 0) {
			return static::wrapIntoRelated($message, $boundary, $eol, $related_parts);
		}

		return static::appendToMixed($message, $boundary, $eol, $mixed_parts);
	}

	/*
		Wraps the first part of the email (multipart/alternative of the text and html parts) into
		multipart/related and puts the inline image parts after it.
	*/
	protected static function wrapIntoRelated($message, $boundary, $eol, $related_parts) {

		$head = '--' . $boundary . $eol;
		$related = $boundary . '_rel';

		$result  = $head;
		$result .= 'Content-Type: multipart/related; type="multipart/alternative"; boundary="' . $related . '"' . $eol . $eol;
		$result .= '--' . $related . $eol;
		$result .= substr($message, strlen($head));

		$result .= $related_parts;
		$result .= '--' . $related . '--' . $eol;

		return $result;
	}

	/*
		Appends the inline image parts to the top multipart/mixed part of the email.
	*/
	protected static function appendToMixed($message, $boundary, $eol, $mixed_parts) {

		// the delimiter of the next part has to start on a new line
		if ($message !== '' && substr($message, -1) != "\n") {
			$message .= $eol;
		}

		return $message . $mixed_parts;
	}

	/*
		Returns the headers and the base64 content of one inline image part, without the starting delimiter.
		An empty string is returned when the image file does not exist.
	*/
	protected static function buildImagePart($cid, $image, $eol) {

		if (empty($image['file']) || empty($image['mime']) || !is_file($image['file'])) {
			return '';
		}

		$content = file_get_contents($image['file']);
		if ($content === false) {
			return '';
		}

		$name = !empty($image['name']) ? $image['name'] : $cid;

		$part  = 'Content-Type: ' . $image['mime'] . '; name="' . $name . '"' . $eol;
		$part .= 'Content-Transfer-Encoding: base64' . $eol;
		$part .= 'Content-Disposition: inline; filename="' . $name . '"' . $eol;
		$part .= 'Content-ID: <' . urlencode($cid) . '>' . $eol . $eol;
		$part .= chunk_split(base64_encode($content), 76, $eol);

		return $part;
	}
}

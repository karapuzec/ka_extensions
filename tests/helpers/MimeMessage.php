<?php

namespace KaExtensionsTests;

/**
 * A small MIME parser of the tests: a raw email (headers and body, any line ending) is split into
 * headers, a decoded body and parts of multipart messages, so the tests check the structure of an
 * email and not only strings in it.
 */
class MimeMessage {

	// lower case header name => list of values (unfolded, not decoded)
	protected $headers = [];

	// 'type/subtype' in lower case, text/plain when the header is missing
	protected $content_type = 'text/plain';

	// parameters of Content-Type: boundary, name, charset
	protected $params = [];

	// the body of a part that is not multipart, decoded by Content-Transfer-Encoding
	protected $body = '';

	/** @var MimeMessage[] */
	protected $parts = [];

	/*
		Parses a raw email or a part of it.
	*/
	public static function parse($raw) {

		$message = new static();

		$raw = str_replace("\r\n", "\n", $raw);

		// headers end with the first empty line, a part without headers starts with an empty line
		if (substr($raw, 0, 1) == "\n") {
			$head = '';
			$body = substr($raw, 1);
		} else {
			$pos = strpos($raw, "\n\n");
			if ($pos === false) {
				$head = $raw;
				$body = '';
			} else {
				$head = substr($raw, 0, $pos);
				$body = substr($raw, $pos + 2);
			}
		}

		$message->parseHeaders($head);
		$message->parseBody($body);

		return $message;
	}

	protected function parseHeaders($head) {

		// folded lines belong to the previous header
		$head = preg_replace("/\n[ \t]+/", ' ', $head);

		foreach (explode("\n", $head) as $line) {
			$pos = strpos($line, ':');
			if ($pos === false) {
				continue;
			}
			$name = strtolower(trim(substr($line, 0, $pos)));
			$this->headers[$name][] = trim(substr($line, $pos + 1));
		}

		$content_type = $this->getHeader('content-type');
		if ($content_type !== '') {
			$this->content_type = strtolower(trim(explode(';', $content_type)[0]));
			$this->params       = static::parseParams($content_type);
		}
	}

	/*
		Returns the parameters of a header value: [name => value], names in lower case.
	*/
	protected static function parseParams($value) {

		$params = [];

		preg_match_all('/;\s*([a-z0-9_-]+)\s*=\s*("([^"]*)"|[^;\s]*)/i', $value, $matches, PREG_SET_ORDER);
		foreach ($matches as $match) {
			$params[strtolower($match[1])] = isset($match[3]) && $match[3] !== '' ? $match[3] : trim($match[2], '"');
		}

		return $params;
	}

	protected function parseBody($body) {

		if (strpos($this->content_type, 'multipart/') === 0 && !empty($this->params['boundary'])) {
			$this->parseParts($body, $this->params['boundary']);
			return;
		}

		$encoding = strtolower($this->getHeader('content-transfer-encoding'));
		if ($encoding == 'base64') {
			$body = base64_decode(preg_replace('/\s+/', '', $body));
		} elseif ($encoding == 'quoted-printable') {
			$body = quoted_printable_decode($body);
		}

		$this->body = $body;
	}

	protected function parseParts($body, $boundary) {

		$delimiter = '--' . $boundary;
		$lines     = explode("\n", $body);
		$part      = null;

		foreach ($lines as $line) {

			$is_delimiter = ($line == $delimiter);
			$is_closing   = ($line == $delimiter . '--');

			if ($is_delimiter || $is_closing) {
				if ($part !== null) {
					$this->parts[] = static::parse(implode("\n", $part));
				}
				if ($is_closing) {
					break;
				}
				$part = [];
				continue;
			}

			// the lines before the first delimiter are a preamble
			if ($part !== null) {
				$part[] = $line;
			}
		}
	}

	/*
		Returns the first value of the header ('' when it is missing), the name is not case sensitive.
	*/
	public function getHeader($name) {
		$name   = strtolower($name);
		$result = isset($this->headers[$name]) ? $this->headers[$name][0] : '';

		return $result;
	}

	/*
		Returns all values of the header.
	*/
	public function getHeaders($name) {
		$name   = strtolower($name);
		$result = isset($this->headers[$name]) ? $this->headers[$name] : [];

		return $result;
	}

	/*
		Returns the header with the encoded words (=?UTF-8?B?...?=) decoded.
	*/
	public function getDecodedHeader($name) {
		$result = iconv_mime_decode($this->getHeader($name), 0, 'UTF-8');

		return $result;
	}

	public function getContentType() {
		return $this->content_type;
	}

	/*
		Returns a parameter of Content-Type (boundary, name, charset), '' when it is missing.
	*/
	public function getParam($name) {
		$result = isset($this->params[$name]) ? $this->params[$name] : '';

		return $result;
	}

	/*
		Returns 'inline' or 'attachment' of Content-Disposition, '' when the header is missing.
	*/
	public function getDisposition() {
		$result = strtolower(trim(explode(';', $this->getHeader('content-disposition'))[0]));

		return $result;
	}

	/*
		Returns the file name of Content-Disposition, '' when it is missing.
	*/
	public function getFilename() {
		$params = static::parseParams($this->getHeader('content-disposition'));
		$result = isset($params['filename']) ? $params['filename'] : '';

		return $result;
	}

	/*
		Returns the Content-ID without the angle brackets.
	*/
	public function getContentId() {
		$result = trim($this->getHeader('content-id'), '<>');

		return $result;
	}

	/*
		Returns the decoded body of a part that is not multipart.
	*/
	public function getBody() {
		return $this->body;
	}

	public function getParts() {
		return $this->parts;
	}

	/*
		Returns the structure as a string, e.g. 'multipart/mixed(multipart/related(multipart/alternative(text/plain,text/html),image/png))'.
	*/
	public function getStructure() {

		$result = $this->content_type;

		if (!empty($this->parts)) {
			$children = [];
			foreach ($this->parts as $part) {
				$children[] = $part->getStructure();
			}
			$result .= '(' . implode(',', $children) . ')';
		}

		return $result;
	}

	/*
		Returns all parts (in any depth, the message itself too) of the content type.
	*/
	public function findParts($content_type) {

		$result = [];

		if ($this->content_type == $content_type) {
			$result[] = $this;
		}

		foreach ($this->parts as $part) {
			$result = array_merge($result, $part->findParts($content_type));
		}

		return $result;
	}

	/*
		Returns all parts that are not multipart (in any depth).
	*/
	public function getLeafParts() {

		$result = [];

		if (empty($this->parts)) {
			$result[] = $this;
		}

		foreach ($this->parts as $part) {
			$result = array_merge($result, $part->getLeafParts());
		}

		return $result;
	}
}

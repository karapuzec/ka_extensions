<?php
/*
	The mail() function of the OpenCart mail adaptor 'mail' (class Mail\Mail) for the mail tests: the
	adaptor is in the namespace Mail, so this function is called instead of the PHP one and the email
	is kept in MailSink instead of being passed to sendmail. The adaptor and its patches by Ka Extensions
	are the real ones.
*/

namespace Mail;

function mail($to, $subject, $message, $headers = '', $params = '') {
	\KaExtensionsTests\Integration\MailSink::addSendmail($to, $subject, $message, $headers, $params);

	return true;
}

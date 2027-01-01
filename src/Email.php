<?php

namespace True;

/**
 * Send email class using SMTP Authentication
 *
 * @version 1.8
 *
 * --- Quick-start with a config file (recommended) ---
 *
 * $mail = new \True\Email;
 * $mail->setConfig('email.ini')   // reads server, port, protocol, authMethod, username, password, fromEmail, fromName
 *      ->addTo('user@domain.com', 'Jane Doe')
 *      ->setSubject('Hello')
 *      ->setHtmlMessage('<p>Hello!</p>')
 *      ->send();
 *
 * --- Config file keys (app/config/email.ini) ---
 * server     = "smtp.domain.com"
 * port       = 587
 * protocol   = "tls"          ; tls or ssl
 * authMethod = "login"        ; plain, login, cram-md5
 * username   = "user@domain.com"
 * password   = "secret"
 * fromEmail  = "user@domain.com"
 * fromName   = "Sender Name"
 *
 * --- Manual construction (legacy) ---
 *
$mail = new \True\Email('domain.com', 587, 'tls', 'plain');  # domain, port, ssl/tls, auth method (plain, login, cram-md5)
$mail->setLogin('user@domain.com', 'password')
->setFrom('user@domain.com', 'name')
->setReplyTo('user@domain.com', 'name')
->addTo('user@domain.com', 'name')
->addCc('user@domain.com', 'name')
->addBcc('user@domain.com', 'name')
->addAttachment(BP.'/path/to/filename.jpg')
->addHeader('header-title', 'header value')
->setCharset('utf-16', 'header value') // default: utf-8;  values: utf-16, utf-32, ascii, iso 8859-1
->setSubject('Test subject')
->setTextMessage('Plain text message')
->setHtmlMessage('<strong>HTML Text Message</strong>')
->setHTMLMessageVariables(['name'=>'John Doe', 'phone'=>'541-555-5555', 'message'=>'Plain text message'])
->setMessageReplaceVariables(['{{first name}}'=>'John', '{{last name}}'=>'Doe'])
->addHeader('X-Auto-Response-Suppress', 'All')
->addDKIM(BP.'/app/data/dkim.private', 'domain.com'); # usually not needed

if ($mail->send()) {
	echo 'SMTP Email has been sent' . PHP_EOL;
} else {
	echo 'An error has occurred. Please check the logs below:' . PHP_EOL;
	pr($mail->getLogs());
}
*/
class Email
{
	const CRLF = "\r\n";
	const OK = 250;

	/** @var string $server */
	protected $server;

	/** @var string $hostname */
	protected $hostname;

	/** @var int $port */
	protected $port;

	/** @var resource $socket */
	protected $socket;

	/** @var string $username */
	protected $username;

	/** @var string $password */
	protected $password;

	/** @var int $connectionTimeout */
	protected $connectionTimeout;

	/** @var int $responseTimeout */
	protected $responseTimeout;

	/** @var string $subject */
	protected $subject;

	/** @var array $to */
	protected $to = array();

	/** @var array $cc */
	protected $cc = array();

	/** @var array $bcc */
	protected $bcc = array();

	/** @var array $from */
	protected $from = array();

	/** @var array $replyTo */
	protected $replyTo = array();

	/** @var array $attachments */
	protected $attachments = array();

	/** @var string|null $protocol */
	protected $protocol = null;

	/** @var string|null $textMessage */
	protected $textMessage = null;

	/** @var string|null $htmlMessage */
	protected $htmlMessage = null;

	/** @var bool $isHTML */
	protected $isHTML = false;

	/** @var bool $isTLS */
	protected $isTLS = false;
	protected $isSSL = false;

	/**
	 * Verify the SMTP server's TLS certificate (name and chain). Turn off
	 * with setVerifyPeer(false) for a server whose certificate is issued for
	 * a different hostname than the one you connect to.
	 * @var bool $verifyPeer
	 */
	protected $verifyPeer = true;
	protected $authMethod = 'plain';

	/** @var array $logs */
	protected $logs = array();

	/** @var string $charset */
	protected $charset = 'utf-8';

	/** @var array $headers */
	protected $headers = array();

	# DKIM variables
	protected $privateKey;
	protected $domainName;
	protected $selector = 'default';
	protected $hashMethod = null;
	protected $insertDKIM = false;

	# message replace variables
	protected $messageReplaceVariables = null;

	# message values output
	protected $messageValuesVariables = null;

	/**
	 * Class constructor
	*  -- Set server name, port, protocal, and auth method
	*
	* @param string $server // hostname domain.com
	* @param int $port // 25, 465 or 587
	* @param string $protocol // leave null for auto detection. Values: tls or ssl
	* @param string $authMethod // Values: plain, login, cram-md5
	*/
	public function __construct($server = 'domain.com', $port = 25, $protocol = 'tls', $authMethod = 'plain')
	{
		$this->port = (int) $port;
		$this->server = $this->sanitizeHeaderValue((string) $server);
		$this->setProtocol($protocol);
		$this->connectionTimeout = 30;
		$this->responseTimeout = 8;
		$this->setAuthMethod($authMethod ?: 'plain');
		$this->hostname = $this->sanitizeHeaderValue((string) gethostname());
		$this->headers['MIME-Version'] = '1.0';
	}

	/**
	 * Configure the mailer from a standard ini file.
	 *
	 * Accepted ini keys:
	 *   server, port, protocol, authMethod, username, password, fromEmail, fromName
	 *
	 * Pass just the filename (e.g. 'email.ini') to resolve from BP/app/config/,
	 * or pass a full absolute path.
	 *
	 * @param string $filename  Filename relative to BP/app/config/, or absolute path.
	 * @return Email
	 */
	public function setConfig(string $filename): self
	{
		if ($filename === '' || str_contains($filename, "\0") || preg_match('#^[a-zA-Z][a-zA-Z0-9+\-.]*://#', $filename)) {
			throw new \InvalidArgumentException("Invalid email config path.");
		}

		if ($filename[0] === '/') {
			$path = realpath($filename);
			if ($path === false || !is_file($path)) {
				throw new \Exception("Email config file not found: $filename");
			}
		} else {
			$base = defined('BP') ? BP . '/app/config/' : __DIR__ . '/../../../app/config/';
			$realBase = realpath($base);
			$path = realpath($base . $filename);
			if ($realBase === false || $path === false || !is_file($path) || !str_starts_with($path, $realBase . DIRECTORY_SEPARATOR)) {
				throw new \Exception("Email config file not found: $filename");
			}
		}

		$c = parse_ini_file($path);
		if ($c === false)
			throw new \Exception("Could not parse email config file: $path");

		if (!empty($c['server']))     $this->server     = $this->sanitizeHeaderValue((string) $c['server']);
		if (!empty($c['port']))       $this->port       = (int) $c['port'];
		if (!empty($c['protocol']))   $this->setProtocol($c['protocol']);
		if (!empty($c['authMethod'])) $this->setAuthMethod($c['authMethod']);

		if (!empty($c['username']) && !empty($c['password']))
			$this->setLogin($c['username'], $c['password']);

		if (!empty($c['fromEmail']))
			$this->setFrom($c['fromEmail'], $c['fromName'] ?? null);

		return $this;
	}

	/**
	 * Add to recipient email address
	*
	* @param string $address
	* @param string|null $name
	* @return Email
	*/
	public function addTo($address, $name = null)
	{
		$this->to[] = array($this->sanitizeAddress((string) $address), $this->sanitizeDisplayName($name));

		return $this;
	}

	/**
	 * Empty other to recipient email address and set one
	*
	* @param string $address
	* @param string|null $name
	* @return Email
	*/
	public function setTo($address, $name = null)
	{
		$this->to = [];
		$this->to[] = array($this->sanitizeAddress((string) $address), $this->sanitizeDisplayName($name));

		return $this;
	}

	/**
	 * Add carbon copy email address
	*
	* @param string $address
	* @param string|null $name
	* @return Email
	*/
	public function addCc($address, $name = null)
	{
		$this->cc[] = array($this->sanitizeAddress((string) $address), $this->sanitizeDisplayName($name));

		return $this;
	}

	/**
	 * Add blind carbon copy email address
	*
	* @param string $address
	* @param string|null $name
	* @return Email
	*/
	public function addBcc($address, $name = null)
	{
		$this->bcc[] = array($this->sanitizeAddress((string) $address), $this->sanitizeDisplayName($name));

		return $this;
	}

	/**
	 * Set email reply to address
	*
	* @param string $address
	* @param string|null $name
	* @return Email
	*/
	public function setReplyTo($address, $name = null)
	{
		$this->replyTo = array($this->sanitizeAddress((string) $address), $this->sanitizeDisplayName($name));

		return $this;
	}

	/**
	 * Add file attachment
	*
	* @param string $attachment
	* @return Email
	*/
	public function addAttachment($attachment)
	{
		$attachment = (string) $attachment;
		if ($attachment === '' || str_contains($attachment, "\0") || preg_match('#^[a-zA-Z][a-zA-Z0-9+\-.]*://#', $attachment)) {
			throw new \InvalidArgumentException("Invalid attachment path.");
		}

		if (is_file($attachment) && is_readable($attachment)) {
			$this->attachments[] = $attachment;
		}

		return $this;
	}

	public function addHeader($name, $value)
	{
		$cleanName = $this->sanitizeHeaderName((string) $name);
		$cleanValue = $this->sanitizeHeaderValue((string) $value);
		$this->headers[$cleanName] = $cleanValue;

		return $this;
	}

	/**
	 * Sign your email with DKIM (DomainKeys Identified Mail) for better deliveribility
	 *
	 * @param string $privateKey full path to key file
	 * @param string $domainName
	 * @param string $selector
	 * @param string $hashMethod rsa-sha256
	 * @return Email
	 */
	public function addDKIM(string $privateKey, string $domainName, string $selector = 'default', string $hashMethod = 'rsa-sha256')
	{
		if ($privateKey === '' || str_contains($privateKey, "\0") || preg_match('#^[a-zA-Z][a-zA-Z0-9+\-.]*://#', $privateKey)) {
			throw new \InvalidArgumentException("Invalid DKIM private key path.");
		}
		if (!is_file($privateKey) || !is_readable($privateKey)) {
			throw new \Exception("DKIM private key file not found or not readable: $privateKey");
		}
		if ($hashMethod !== 'rsa-sha256') {
			throw new \InvalidArgumentException("Only rsa-sha256 is supported for DKIM signing.");
		}

		$this->insertDKIM = true;
		$this->privateKey = file_get_contents($privateKey);
		$this->domainName = $this->sanitizeHeaderValue($domainName);
		$this->selector = $this->sanitizeHeaderValue($selector);
		$this->hashMethod = $hashMethod;

		return $this;
	}

	private function generateDKIM(string $body = '')
	{
		if (is_null($this->hashMethod)) {
			$this->hashMethod = 'rsa-sha256';
		}

		if ($this->hashMethod !== 'rsa-sha256') {
			throw new \Exception("Only rsa-sha256 is supported for DKIM signing. " . $this->hashMethod . " provided.");
		}

		$pkeyId = openssl_get_privatekey($this->privateKey, '');

		if (!$pkeyId)
			throw new \Exception('Unable to load DKIM Private Key ['.openssl_error_string().']');

		// Relaxed body canonicalization (RFC 6376 Section 3.4.4)
		$canonBody = str_replace(["\r\n", "\r"], "\n", $body);
		$canonBody = preg_replace('/[ \t]+/', ' ', $canonBody);
		$canonBody = preg_replace('/[ \t]+\n/', "\n", $canonBody);
		$canonBody = rtrim($canonBody, "\n") . "\n";
		$canonBody = str_replace("\n", self::CRLF, $canonBody);
		$bodyHash = base64_encode(hash('sha256', $canonBody, true));

		// Relaxed header canonicalization (RFC 6376 Section 3.4.2)
		$signedHeaderNames = [];
		$canonHeaders = '';
		foreach ($this->headers as $k => $v) {
			$lowerKey = strtolower(trim($k));
			if ($lowerKey === 'dkim-signature' || $lowerKey === 'return-path') {
				continue;
			}
			$signedHeaderNames[] = $lowerKey;
			$canonVal = trim(preg_replace('/[ \t]+/', ' ', str_replace(["\r", "\n"], '', $v)));
			$canonHeaders .= $lowerKey . ':' . $canonVal . self::CRLF;
		}

		$dkimHeaderValue = 'v=1; a=rsa-sha256; c=relaxed/relaxed; '
			. 'd=' . $this->domainName . '; '
			. 's=' . $this->selector . '; '
			. 'h=' . implode(':', $signedHeaderNames) . '; '
			. 'bh=' . $bodyHash . '; '
			. 'b=';

		$toSign = $canonHeaders . 'dkim-signature:' . trim(preg_replace('/[ \t]+/', ' ', $dkimHeaderValue));

		if (!openssl_sign($toSign, $signature, $pkeyId, OPENSSL_ALGO_SHA256)) {
			throw new \Exception('Unable to sign DKIM Hash ['.openssl_error_string().']');
		}

		$this->addHeader('DKIM-Signature', $dkimHeaderValue . base64_encode($signature));
	}

	/**
	 * Set SMTP Login authentication
	*
	* @param string $username
	* @param string $password
	* @return Email
	*/
	public function setLogin($username, $password)
	{
		$this->username = $username;
		$this->password = $password;

		return $this;
	}

	/**
	 * Get message character set
	*
	* @param string $charset
	* @return Email
	*/
	public function setCharset($charset)
	{
		$charset = trim((string) $charset);
		if (!preg_match('/^[A-Za-z0-9_\-.]+$/', $charset)) {
			throw new \InvalidArgumentException("Invalid charset: $charset");
		}
		$this->charset = $charset;

		return $this;
	}

	/**
	 * Set SMTP Server protocol
	* -- default value is null (no secure protocol)
	*
	* @param string $protocol 'tls'
	* @return Email
	*/
	public function setProtocol(?string $protocol)
	{
		$protocol = strtolower(trim((string) $protocol));
		$this->isTLS = false;
		$this->isSSL = false;

		if ($protocol === 'tls') {
			$this->isTLS = true;
		} elseif ($protocol === 'ssl') {
			$this->isSSL = true;
		}

		$this->protocol = $protocol !== '' ? $protocol : null;

		return $this;
	}

	/**
	 * Enable or disable TLS certificate verification for the SMTP connection.
	 * @param bool $verify
	 * @return self
	 */
	public function setVerifyPeer(bool $verify): self
	{
		$this->verifyPeer = $verify;
		return $this;
	}

	/**
	 * Set the Auth Method
	 *
	 * @param string $method # lowercase version: plain, login, cram-md5, digest-md5
	 * @return Email
	 */
	public function setAuthMethod(?string $method)
	{
		$method = strtolower(trim((string) $method));
		if ($method === '') {
			$method = 'plain';
		}
		if (!preg_match('/^[a-z0-9\-]+$/', $method)) {
			throw new \InvalidArgumentException("Invalid auth method: $method");
		}
		$this->authMethod = $method;

		return $this;
	}

	/**
	 * Set from email address and/or name
	*
	* @param string $address
	* @param string|null $name
	* @return Email
	*/
	public function setFrom($address, $name = null)
	{
		$this->from = array($this->sanitizeAddress((string) $address), $this->sanitizeDisplayName($name));

		return $this;
	}

	/**
	 * Set email subject string
	*
	* @param string $subject
	* @return Email
	*/
	public function setSubject($subject)
	{
		$this->subject = $this->sanitizeHeaderValue((string) $subject);

		return $this;
	}

	/**
	 * Set plain text message body
	*
	* @param string $message
	* @return Email
	*/
	public function setTextMessage($message)
	{
		$this->textMessage = $message;

		return $this;
	}

	/**
	 * Set html message body
	*
	* @param string $message
	* @return Email
	*/
	public function setHtmlMessage($message)
	{
		$this->htmlMessage = $message;

		return $this;
	}

	/**
	 * Set key/values to outout in HTML message body
	*
	* @param array $params ['name'=>'My Name', 'message'=>"The Message\nthis is just plan text."]
	* <p>My Name</p>
	*
	* <p>The Message<br>
	* this is just plan text.</p>
	*
	* The variables get outputted in the order you put them in the array.
	* If it finds a message key, it will convert the value to html.
	* 
	* @return Email
	*/
	public function setHTMLMessageVariables($params): object
	{
		if (is_object($params))
			$params = (array) $params;

		if (!is_array($params))
			throw new \Exception("setHTMLMessageVariables needs to be passed an array or object");
		
		$this->messageValuesVariables = $params;
		
		return $this;
	}

	/**
	 * 
	 *
	 * @param array $params ['{find_string}'=>'Replace with string']
	 * @return void
	 */
	public function setMessageReplaceVariables(array $params): object
	{
		$this->messageReplaceVariables = $params;
		
		return $this;
	}

	/**
	 * Get log array
	* -- contains commands and responses from SMTP server
	*
	* @return array
	*/
	public function getLogs()
	{
		return $this->logs;
	}

	/**
	 * Send email to recipient via mail server
	*
	* @return bool
	*/
	public function send()
	{
		$message = '';

		if (count($this->to) == 0)
			throw new \Exception("The to email and name are missing!");

		if (count($this->from) == 0)
			throw new \Exception("The from email and name are missing!");

		if (empty($this->subject))
			throw new \Exception("The email subject missing!");
		
		// stream_socket_client (not fsockopen) so the SSL context can carry the
		// peer-verification settings for both ssl:// and STARTTLS connections.
		$context = stream_context_create(['ssl' => [
			'verify_peer' => $this->verifyPeer,
			'verify_peer_name' => $this->verifyPeer,
			'allow_self_signed' => !$this->verifyPeer,
		]]);
		$this->socket = @stream_socket_client(
			$this->getServer() . ':' . $this->port,
			$errorNumber,
			$errorMessage,
			$this->connectionTimeout,
			STREAM_CLIENT_CONNECT,
			$context
		);

		$this->logs['SocketInfo'] = "Server: ".$this->getServer()."; Port: ".$this->port;
		$this->logs['Socket'] = "Error:".$errorNumber." ".$errorMessage;

		if (!is_resource($this->socket)) {			
			return false;
		}

		stream_set_timeout($this->socket, $this->connectionTimeout);

		$this->logs['CONNECTION'] = $this->getResponse();
		$this->logs['HELLO'][1] = $this->sendCommand('EHLO ' . $this->hostname);

		if ($this->isTLS) {
			$this->logs['STARTTLS'] = $this->sendCommand('STARTTLS');
			if (substr($this->logs['STARTTLS'], 0, 3) == "220") {
				$cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
				if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
					$cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
				}
				$crypto = @stream_socket_enable_crypto($this->socket, true, $cryptoMethod);
				if ($crypto !== true) {
					$err = error_get_last();
					$this->logs['STARTTLS_ERRORS'] = 'TLS handshake failed' . (!empty($err['message']) ? ': ' . $err['message'] : '') . ' (use setVerifyPeer(false) if the certificate name does not match the host).';
					fclose($this->socket);
					return false;
				}
				$this->logs['HELLO'][2] = $this->sendCommand('EHLO ' . $this->hostname);
			} else {
				$this->logs['STARTTLS_ERRORS'] = "Server did not respond with 220 successful. Aborting to prevent plaintext downgrade.";
				$this->logs['QUIT'] = $this->sendCommand('QUIT');
				fclose($this->socket);
				return false;
			}
		}

		$method = strtolower((string) $this->authMethod);
		$this->logs['AUTH'] = 'AUTH '.strtoupper($method).': '.$this->sendCommand('AUTH '.strtoupper($method));

		if ($method === 'plain') {
			// RFC 4616: a single base64("\0username\0password") line follows the 334.
			$authResp = $this->sendCommand(base64_encode("\0".$this->username."\0".$this->password));
			$this->logs['CREDENTIALS'] = $authResp;
		} else {
			// LOGIN (and lib's existing default): two-step username then password.
			$this->logs['USERNAME'] = $this->sendCommand(base64_encode($this->username));
			$authResp = $this->sendCommand(base64_encode($this->password));
			$this->logs['PASSWORD'] = $authResp;
		}

		if (substr($authResp, 0, 3) !== '235') {
			$this->logs['QUIT'] = $this->sendCommand('QUIT');
			fclose($this->socket);
			return false;
		}

		$this->logs['MAIL_FROM'] = $this->sendCommand('MAIL FROM: <' . $this->from[0] . '>');
		if (substr($this->logs['MAIL_FROM'], 0, 3) !== '250') {
			$this->logs['QUIT'] = $this->sendCommand('QUIT');
			fclose($this->socket);
			return false;
		}

		$recipients = array_merge($this->to, $this->cc, $this->bcc);
		foreach ($recipients as $address) {
			$rcptResp = $this->sendCommand('RCPT TO: <' . $address[0] . '>');
			$this->logs['RECIPIENTS'][] = $rcptResp;
			$rcptCode = substr($rcptResp, 0, 3);
			if ($rcptCode !== '250' && $rcptCode !== '251') {
				$this->logs['QUIT'] = $this->sendCommand('QUIT');
				fclose($this->socket);
				return false;
			}
		}

		$this->headers['Date'] = date('r');
		// RFC 2047-encode non-ASCII subjects — a raw UTF-8 subject header is
		// mis-rendered by clients ("—" becomes "â") and is a spam signal.
		$cleanSubject = $this->sanitizeHeaderValue($this->subject);
		$this->headers['Subject'] = preg_match('/[^\x20-\x7E]/', $cleanSubject)
			? '=?UTF-8?B?' . base64_encode($cleanSubject) . '?='
			: $cleanSubject;
		$this->headers['From'] = $this->formatAddress($this->from);
		$this->headers['Return-Path'] = $this->formatAddress($this->from);
		$this->headers['To'] = $this->formatAddressList($this->to);

		if (count($this->replyTo) > 0) {
			$this->headers['Reply-To'] = $this->formatAddress($this->replyTo);
		}

		if (count($this->cc) > 0) {
			$this->headers['Cc'] = $this->formatAddressList($this->cc);
		}

		// Bcc recipients are delivered via RCPT TO above and intentionally omitted from message headers.

		$this->headers['Message-ID'] = '<'.time().'-'.md5($this->from[0].$this->to[0][0]).'@'.$this->server.'>';
		$this->headers['Accept-Language'] = "en-US";
		$this->headers['Content-Language'] = "en-US";

		$boundary = md5(uniqid(microtime(true), true));

		if (!empty($this->attachments)) {
			$this->headers['Content-Type'] = 'multipart/mixed; boundary="mixed-' . $boundary . '"';
			$message = '--mixed-' . $boundary . self::CRLF;
			$message .= 'Content-Type: multipart/alternative; boundary="alt-' . $boundary . '"' . self::CRLF . self::CRLF;
		} else {
			$this->headers['Content-Type'] = 'multipart/alternative; boundary="alt-' . $boundary . '"';
		}

		if (!empty($this->textMessage)) {
			$message .= '--alt-' . $boundary . self::CRLF;
			$message .= 'Content-Type: text/plain; charset=' . $this->charset . self::CRLF;
			$message .= 'Content-Transfer-Encoding: base64' . self::CRLF . self::CRLF;
			$message .= chunk_split(base64_encode($this->textMessage)) . self::CRLF;
		}

		if (is_array($this->messageValuesVariables)) {
			foreach ($this->messageValuesVariables as $key => $value) {
				if ($key == 'message') {
					$this->htmlMessage .= \True\Functions::txt2html(strip_tags((string) $value));
				} else {
					$escaped = htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
					$this->htmlMessage .= "<p>{$escaped}</p>";
				}
			}
		}

		if (!empty($this->htmlMessage)) {
			if (is_array($this->messageReplaceVariables)) {
				$searchStrings = array_keys($this->messageReplaceVariables);
				$replaceStrings = array_values($this->messageReplaceVariables);
				$this->htmlMessage = str_replace($searchStrings, $replaceStrings, $this->htmlMessage);
			}

			$message .= '--alt-' . $boundary . self::CRLF;
			$message .= 'Content-Type: text/html; charset=' . $this->charset . self::CRLF;
			$message .= 'Content-Transfer-Encoding: base64' . self::CRLF . self::CRLF;
			$message .= chunk_split(base64_encode($this->htmlMessage)) . self::CRLF;
		}

		$message .= '--alt-' . $boundary . '--' . self::CRLF . self::CRLF;

		if (!empty($this->attachments)) {
			foreach ($this->attachments as $attachment) {
				$filename = addcslashes($this->sanitizeHeaderValue(pathinfo($attachment, PATHINFO_BASENAME)), '\\"');
				$contents = file_get_contents($attachment);
				$type = mime_content_type($attachment);
				if (!$type) {
					$type = 'application/octet-stream';
				}
				$type = $this->sanitizeHeaderValue($type);

				$message .= '--mixed-' . $boundary . self::CRLF;
				$message .= 'Content-Type: ' . $type . '; name="' . $filename . '"' . self::CRLF;
				$message .= 'Content-Disposition: attachment; filename="' . $filename . '"' . self::CRLF;
				$message .= 'Content-Transfer-Encoding: base64' . self::CRLF . self::CRLF;
				$message .= chunk_split(base64_encode($contents)) . self::CRLF;
			}

			$message .= '--mixed-' . $boundary . '--';
		}

		if ($this->insertDKIM) {
			$this->generateDKIM($message);
		}

		$headers = '';
		foreach ($this->headers as $k => $v) {
			$headers .= $this->sanitizeHeaderName((string) $k) . ': ' . $this->sanitizeHeaderValue((string) $v) . self::CRLF;
		}

		$this->logs['DATA'][1] = $this->sendCommand('DATA');
		if (substr($this->logs['DATA'][1], 0, 3) !== '354') {
			$this->logs['QUIT'] = $this->sendCommand('QUIT');
			fclose($this->socket);
			return false;
		}

		// RFC 5321 Section 4.5.2 dot-stuffing to prevent premature DATA termination / SMTP smuggling.
		$dataPayload = preg_replace('/^\./m', '..', $headers . self::CRLF . $message);
		$this->logs['DATA'][2] = $this->sendCommand($dataPayload . self::CRLF . '.');
		$this->logs['QUIT'] = $this->sendCommand('QUIT');
		fclose($this->socket);

		return substr($this->logs['DATA'][2], 0, 3) === '250';
	}

	/**
	 * Get server url
	* -- if set SMTP protocol then prepend it to server
	*
	* @return string
	*/
	protected function getServer()
	{
		// SMTPS (port 465 / protocol=ssl) requires a TLS-wrapped socket from the start.
		// fsockopen needs the ssl:// transport prefix; otherwise the server never sends
		// a banner and every subsequent SMTP command silently fails.
		if (!empty($this->isSSL)) {
			return 'ssl://' . $this->server;
		}
		return $this->server;
	}

	/**
	 * Get Mail Server response
	* @return string
	*/
	protected function getResponse()
	{
		$response = '';
		stream_set_timeout($this->socket, $this->responseTimeout);
		while (($line = fgets($this->socket, 515)) !== false) {
			$response .= trim($line) . "\n";
			if (substr($line, 3, 1) == ' ') {
					break;
			}
		}

		return trim($response);
	}

	/**
	 * Send command to mail server
	*
	* @param string $command
	* @return string
	*/
	protected function sendCommand($command)
	{
		fputs($this->socket, $command . self::CRLF);

		return $this->getResponse();
	}

	/**
	 * Validate and sanitize an email address to prevent SMTP command / header injection.
	 *
	 * @param string $address
	 * @return string
	 */
	protected function sanitizeAddress(string $address): string
	{
		$address = trim($address);
		if ($address === '' || preg_match('/[\r\n\0<>]/', $address) || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
			throw new \InvalidArgumentException("Invalid email address: $address");
		}
		return $address;
	}

	/**
	 * Sanitize an optional display name for email headers.
	 *
	 * @param string|null $name
	 * @return string|null
	 */
	protected function sanitizeDisplayName(?string $name): ?string
	{
		if ($name === null) {
			return null;
		}
		$clean = trim($this->sanitizeHeaderValue($name));
		return $clean === '' ? null : $clean;
	}

	/**
	 * Strip CR, LF, and NUL bytes from header values.
	 *
	 * @param string $value
	 * @return string
	 */
	protected function sanitizeHeaderValue(string $value): string
	{
		return str_replace(["\r", "\n", "\0"], '', $value);
	}

	/**
	 * Validate and sanitize an RFC 5322 header field name.
	 *
	 * @param string $name
	 * @return string
	 */
	protected function sanitizeHeaderName(string $name): string
	{
		$clean = preg_replace('/[^A-Za-z0-9\-]/', '', trim($name));
		if ($clean === '') {
			throw new \InvalidArgumentException("Invalid header name.");
		}
		return $clean;
	}

	/**
	 * Format email address (with name)
	*
	* @param array $address
	* @return string
	*/
	protected function formatAddress($address)
	{
		if (empty($address[1])) {
			return $address[0];
		}

		$name = $this->sanitizeHeaderValue((string) $address[1]);
		if (preg_match('/[^\x20-\x7E]/', $name)) {
			$encoded = '=?UTF-8?B?' . base64_encode($name) . '?=';
			return $encoded . ' <' . $address[0] . '>';
		}

		return '"' . addcslashes($name, '\\"') . '" <' . $address[0] . '>';
	}

	/**
	 * Format email address to list
	*
	* @param array $addresses
	* @return string
	*/
	protected function formatAddressList(array $addresses)
	{
		$data = array();
		foreach ($addresses as $address) {
			$data[] = $this->formatAddress($address);
		}

		return implode(', ', $data);
	}
}

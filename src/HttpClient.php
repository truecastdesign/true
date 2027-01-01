<?php
namespace True;

class HttpClient
{
	/**
	 * Creates a request to a server. Use the get, post, etc. methods to access it.
	 *
	 * @param string $method GET, POST, etc
	 * @param string $endpoint 'https://www.server.com'
	 * @param callable|null $callable function($response) {}
	 * @param mixed $body
	 * @param array $options ['type'=>'json|xml|form', 'timeout'=>'60', 'tlsv1.2'=>true, 'proxy'=>'', 'query'=>[], 'headers'=>[]]
	 * @return void
	 */
	public function request($method, $endpoint, $callable, $body = '', $options = [])
	{
		$method = strtoupper(trim((string) $method));
		$options = is_array($options) ? $options : [];
		$headers = [];

		$scheme = strtolower((string) parse_url((string) $endpoint, PHP_URL_SCHEME));
		if ($scheme !== 'http' && $scheme !== 'https') {
			throw new \InvalidArgumentException("Unsupported URL scheme: $scheme");
		}

		if (array_key_exists('headers', $options)) {
			if (is_array($options['headers'])) {
				$headers = $options['headers'];
			} else {
				$headers[] = $options['headers'];
			}
		}

		$timeout = array_key_exists('timeout', $options) ? max(1, (int) $options['timeout']) : 60;

		if (array_key_exists('type', $options)) {
			if ($options['type'] == 'json') {
				$headers[] = 'Content-Type: application/json';
			} elseif ($options['type'] == 'xml') {
				$headers[] = 'Content-Type: application/xml';
			} elseif ($options['type'] == 'form') {
				$headers[] = 'Content-Type: application/x-www-form-urlencoded';
			}
		} else {
			$options['type'] = 'text';
		}

		if (array_key_exists('query', $options) && is_array($options['query'])) {
			$separator = str_contains($endpoint, '?') ? '&' : '?';
			$endpoint = $endpoint . $separator . http_build_query($options['query']);
		}

		if (is_array($body) && count($body) > 0) {
			if ($options['type'] == 'json') {
				$body = json_encode($body);
				$headers[] = 'Accept: application/json';
			} elseif ($options['type'] == 'xml') {
				$xml = new \SimpleXMLElement('<root/>');
				array_walk_recursive($body, array($xml, 'addChild'));
				$body = $xml->asXML();
			} elseif ($options['type'] == 'form') {
				$body = http_build_query($body);
			}
		}

		$bodyStr = is_string($body) ? $body : '';
		if ($bodyStr !== '') {
			$headers[] = 'Content-Length: ' . strlen($bodyStr);
		}

		// Strip CR/LF from headers to prevent header injection
		$cleanHeaders = [];
		foreach ($headers as $h) {
			$cleanHeaders[] = str_replace(["\r", "\n", "\0"], '', (string) $h);
		}

		$ch = curl_init($endpoint);
		if ($ch === false) {
			throw new \RuntimeException("Failed to initialize cURL session.");
		}

		$curlOpts = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS => 5,
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_CONNECTTIMEOUT => $timeout,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_HTTPHEADER => $cleanHeaders,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
		];

		if ($bodyStr !== '') {
			$curlOpts[CURLOPT_POSTFIELDS] = $bodyStr;
		}

		if (!empty($options['proxy'])) {
			$curlOpts[CURLOPT_PROXY] = (string) $options['proxy'];
		}

		curl_setopt_array($ch, $curlOpts);
		$rawResponse = curl_exec($ch);
		$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
		curl_close($ch);

		$response = (object) [
			'version' => '',
			'status' => '',
			'headers' => [],
			'body' => '',
		];

		if (is_string($rawResponse)) {
			$rawHeaderBlock = substr($rawResponse, 0, $headerSize);
			$response->body = trim(substr($rawResponse, $headerSize));

			// When redirects occur, use the final response header block
			$headerBlocks = preg_split("/\r\n\r\n/", trim($rawHeaderBlock));
			$finalHeaderBlock = end($headerBlocks) ?: '';
			$resHeaders = explode("\r\n", $finalHeaderBlock);

			if (!empty($resHeaders[0])) {
				$statusParts = explode(' ', $resHeaders[0], 3);
				$response->version = $statusParts[0] ?? '';
				$response->status = $statusParts[1] ?? '';
			}

			foreach ($resHeaders as $header) {
				if (!preg_match('/^([^:]+):(.*)$/', $header, $output)) continue;

				if ($output[1] == 'Set-Cookie') {
					$response->headers['Cookies'][] = $output[2];
				} else {
					$response->headers[$output[1]] = $output[2];
				}
			}
		}

		if (is_callable($callable)) {
			call_user_func_array($callable, [$response]);
		}
	}
}
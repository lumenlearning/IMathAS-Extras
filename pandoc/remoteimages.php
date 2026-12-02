<?php
/**
 * Embeds images from allowlisted hosts in the HTML as data URIs.
 *
 * html2docx.php runs pandoc with --sandbox, so pandoc fetches no images itself.
 * Images on hosts listed in the IMAGE_HOST_ALLOWLIST environment variable
 * (comma-separated hostnames, set from Parameter Store) are fetched here over
 * https and inlined. Every other image is left unchanged, and pandoc replaces
 * it with its alt text. The sandbox is the security boundary: an image this
 * file does not inline is lost from the Word file, never fetched.
 */

const REMOTE_IMAGE_TIMEOUT_SECONDS = 10;

/**
 * Replaces the src of each allowlisted <img> with a data URI.
 *
 * @param string $html Document HTML.
 * @return string The HTML with allowlisted images inlined.
 */
function inlineRemoteImages($html) {
	$allowlist = remoteImageHostAllowlist();
	if (count($allowlist) === 0) {
		return $html;
	}
	$fetched = array();
	return preg_replace_callback(
		'/(<img\b[^>]*?\bsrc\s*=\s*)(["\'])(.*?)\2/is',
		function ($matches) use ($allowlist, &$fetched) {
			$url = html_entity_decode($matches[3], ENT_QUOTES | ENT_HTML5);
			if (!isAllowlistedImageUrl($url, $allowlist)) {
				return $matches[0];
			}
			if (!array_key_exists($url, $fetched)) {
				$fetched[$url] = fetchImageAsDataUri($url);
			}
			if ($fetched[$url] === null) {
				return $matches[0];
			}
			return $matches[1].$matches[2].$fetched[$url].$matches[2];
		},
		$html
	);
}

/**
 * @return string[] Lowercased hostnames from IMAGE_HOST_ALLOWLIST.
 */
function remoteImageHostAllowlist() {
	$hosts = array_map('trim', explode(',', strtolower((string) getenv('IMAGE_HOST_ALLOWLIST'))));
	return array_values(array_filter($hosts, 'strlen'));
}

/**
 * True for an https URL on the default port whose host exactly matches an allowlist entry.
 *
 * @param string $url Image URL.
 * @param string[] $allowlist Lowercased hostnames.
 * @return bool
 */
function isAllowlistedImageUrl($url, $allowlist) {
	$parts = parse_url($url);
	if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
		return false;
	}
	if (strtolower($parts['scheme']) !== 'https') {
		return false;
	}
	if (isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
		return false;
	}
	return in_array(strtolower($parts['host']), $allowlist, true);
}

/**
 * Fetches an image without following redirects.
 *
 * @param string $url Allowlisted https URL.
 * @return string|null A data URI, or null when the fetch fails or does not return HTTP 200.
 */
function fetchImageAsDataUri($url) {
	$curl = curl_init($url);
	curl_setopt_array($curl, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
		CURLOPT_TIMEOUT => REMOTE_IMAGE_TIMEOUT_SECONDS,
	));
	$body = curl_exec($curl);
	$status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
	curl_close($curl);
	if ($body === false || $status !== 200) {
		error_log("html2docx: image not embedded, HTTP $status from $url");
		return null;
	}
	$mimeType = (new finfo(FILEINFO_MIME_TYPE))->buffer($body);
	return 'data:'.$mimeType.';base64,'.base64_encode($body);
}

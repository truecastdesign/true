<?php
namespace True;

/**
 * PHP template system
 *
 * @package True 6 framework
 * @author Daniel Baldwin
 * @version 5.14
 */

class PhpView
{
	# used keys: js, css, head, body, footer_controls, admin, cache
	private $vars = [];
	static $version = "5.14";

	private $metaData = ['_metaTitle'=>'', '_metaDescription'=>'', '_metaLinkText'=>'', '_js'=>'', '_css'=>''];

	public $definedMetaVars = ['base_path', 'assets_path', 'base_assets_path', 'layout', '404', '401', '403', 'error_page', 'cache', 'variables', 'styles', 'css', 'js', 'headHtml', 'headOutput', 'title', 'description', 'keywords', 'canonical', 'modified', 'created', 'timezone', 'footer_controls', 'head', 'body', 'admin', 'status'];

	# Head systems
	private $headMeta = [];		// deduped meta tags
	private $headLinks = [];	// deduped link tags
	private $headStyles = [];	// {style} blocks
	private $headScripts = [];	// {script} blocks
	private $headRaw = '';		// {head} blocks (raw injection)
	private $jsonld = [];		// {jsonld} blocks

	# Breadcrumbs
	private $breadcrumbs = [];				// [['name'=>..., 'url'=>...], ...] from breadcrumb[] meta
	private $breadcrumbsDelimiter = '&gt;';	// HTML separator between crumbs; set via setBreadcrumbsDelimiter()

	# Site-wide defaults loaded from an ini file (set via setDefaults())
	private $defaultsIniPath = null;

	public function __construct($args = null)
	{
		global $App;

		if (isset($App->config->site->public_dir)) $publicDir = $App->config->site->public_dir;
		else $publicDir = 'public_html';

		# from root; end with /; ex: BP.'/app/views/'
		$this->vars['base_path'] = (isset($args['base_path'])? $args['base_path']:BP.'/app/views/');

		# from root; end with /; ex: '/assets/'
		$this->vars['assets_path'] = (isset($args['assets_path'])? $args['assets_path']:'/assets/');

		# from root; end with /; ex: BP.'/public_html/assets/'
		$this->vars['base_assets_path'] = (isset($args['assets_path'])? $args['assets_path']:BP.'/'.$publicDir.'/assets/');

		# from root; end with /; ex: BP.'/app/views/_layouts/base.phtml'
		$this->vars['layout'] = (isset($args['layout'])? $args['layout']:BP.'/app/views/_layouts/base.phtml');

		# put in base_path dir; ex: 404-error.phtml
		$this->vars['404'] = (isset($args['404'])? $args['404']:'404-error.phtml');

		# put in base_path dir; ex: 401-error.phtml
		$this->vars['401'] = (isset($args['401'])? $args['401']:'401-error.phtml');

		# put in base_path dir; ex: 403-error.phtml
		$this->vars['403'] = (isset($args['403'])? $args['403']:'403-error.phtml');

		# put in base_path dir; ex: error.phtml
		$this->vars['error_page'] = (isset($args['error_page'])? $args['error_page']:'error.phtml');

		# turn on or off page caching
		$this->vars['cache'] = (isset($args['cache'])? $args['cache']:true);
		$this->vars['replacements'] = [];

		# global variables for layout template
		$this->vars['variables'] = (isset($args['variables'])? $args['variables']:[]);

		# styles
		$this->vars['styles'] = '';

		# defaults
		$this->vars['headHtml'] = '';
		$this->vars['headOutput'] = '';
	}

	/**
	 * Used to add global css and js files
	 *
	 * @return void
	 **/
	public function __set($key, $value)
	{
		switch ($key) {
			case 'variables':
				$this->vars['variables'] = array_merge($this->vars['variables'], $value);
			break;
			case 'css':
			case 'js':
				if (!empty($this->vars[$key])) $this->vars[$key] .= ', '.$value;
				else $this->vars[$key] = $value;
			break;
			default:
				$this->vars[$key] = $value;
		}
	}

	/**
	 * Placeholder replacements for the rendered page: ['{cfName}' => '<input …>', …].
	 *
	 * A controller runs its PHP and hands the resulting HTML here; the view
	 * holds only the placeholder, so it stays plain HTML the page editor can
	 * open, edit and save without touching any PHP. Applied to the view's
	 * output (not the layout) along with {partial:…} and {breadcrumbs}.
	 * Several calls merge; a later call wins on the same key.
	 */
	public function replace(array $map): void
	{
		$this->vars['replacements'] = array_merge($this->vars['replacements'] ?? [], $map);
	}

	/**
	 * Resolve {if name}…{else}…{endif} blocks in a view body.
	 *
	 * `name` is a key given to replace(), with or without its braces; the
	 * block is kept when that value is truthy (anything but '', '0', null or
	 * false) and dropped otherwise. `{if not name}` inverts the test. Blocks
	 * nest; the innermost is resolved first. Like the placeholders, the tags
	 * are plain text, so a visual page editor round-trips them untouched.
	 *
	 *   {if windowDays}
	 *     <p>Returns are accepted within <strong>{windowDays} days</strong>.</p>
	 *   {else}
	 *     <p>There's no fixed return window.</p>
	 *   {endif}
	 */
	public static function conditionals(string $html, array $values): string
	{
		if (strpos($html, '{if ') === false) return $html;

		$truthy = function (string $name) use ($values): bool {
			foreach (['{' . $name . '}', $name] as $key) {
				if (array_key_exists($key, $values)) {
					$v = $values[$key];
					return !($v === '' || $v === '0' || $v === null || $v === false || $v === 0 || $v === []);
				}
			}
			return false;
		};

		// Innermost blocks first: a body that contains no further {if …}.
		$pattern = '/\{if\s+(not\s+)?([A-Za-z0-9_]+)\s*\}((?:(?!\{if\s).)*?)\{endif\}/s';
		for ($guard = 0; $guard < 200; $guard++) {
			$out = preg_replace_callback($pattern, function ($m) use ($truthy) {
				$keep  = $truthy($m[2]);
				if (trim($m[1]) !== '') $keep = !$keep;
				$parts = preg_split('/\{else\}/', $m[3], 2);
				return $keep ? $parts[0] : ($parts[1] ?? '');
			}, $html, -1, $count);
			if ($out === null || $count === 0) break;
			$html = $out;
		}
		return $html;
	}

	/**
	 * force adding to var array
	 *
	 * @param string $key
	 * @param string|array $value
	 * @return void
	 */
	public function addVar($key, $value)
	{
		switch ($key) {
			case 'variables':
				$this->vars['variables'] = array_merge($this->vars['variables'], $value);
			break;
			case 'css':
			case 'js':
				if (!empty($this->vars[$key])) $this->vars[$key] .= ', '.$value;
				else $this->vars[$key] = $value;
			break;
			default:
				$this->vars[$key] = $value;
		}
	}

	/**
	 * Use to access values in the $vars array
	 */
	public function __get($key)
	{
		if (array_key_exists($key, $this->vars)) return $this->vars[$key];
		return '';
	}

	public function __unset($key) { $this->vars[$key] = ''; }

	public function isset(string $key) { return isset($this->vars[$key]); }

	public function __isset($key) { return isset($this->vars[$key]); }

	public function __call(string $name, array $args)
	{
		switch ($name) {
			case 'created':
				if (!isset($this->vars['created'])) $this->vars['created'] = date("Y-m-d");
				$DateTime = new \DateTime($this->vars['created']);
				return $DateTime->format($args[0]);
			break;
			case 'modified':
				$DateTime = new \DateTime($this->vars['modifiedRaw']);
				return $DateTime->format($args[0]);
			break;
		}
	}

	/* =======================
		HEAD HELPERS
	======================= */

	private function resetHeadBuckets()
	{
		$this->headMeta = [];
		$this->headLinks = [];
		$this->headStyles = [];
		$this->headScripts = [];
		$this->headRaw = '';
		$this->jsonld = [];
		$this->breadcrumbs = [];
	}

	private function e($s)
	{
		// decode first so INI values like &amp; don't become &amp;amp;
		return htmlspecialchars(html_entity_decode((string)$s, ENT_QUOTES, 'UTF-8'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	private function inferMetaAttr($key)
	{
		$k = strtolower($key);
		if (strpos($k, 'og:') === 0) return 'property';
		if (strpos($k, 'fb:') === 0) return 'property';
		if (strpos($k, 'article:') === 0) return 'property';
		return 'name'; // twitter:* and everything else
	}

	private function addHeadMeta($attr, $key, $content)
	{
		$attr = strtolower(trim($attr));
		$k = $attr.'|'.$key;
		$this->headMeta[$k] = ['attr'=>$attr, 'key'=>$key, 'content'=>$content];
	}

	private function addHeadMetaFromIniKey($iniKey, $value)
	{
		$iniKey = trim($iniKey);

		// Explicit prefix: property:, name:, http-equiv:, link:
		if (strpos($iniKey, ':') !== false) {
			list($prefix, $rest) = explode(':', $iniKey, 2);
			$prefix = strtolower($prefix);
			$rest = trim($rest);

			if ($prefix === 'property' || $prefix === 'name' || $prefix === 'http-equiv') {
				$this->addHeadMeta($prefix, $rest, $value);
				return;
			}

			if ($prefix === 'link') {
				$this->addHeadLink($rest, $value);
				return;
			}
		}

		// Fallback: normal <meta name="...">
		$this->addHeadMeta('name', $iniKey, $value);
	}

	private function addHeadLink($rel, $href)
	{
		$rel = strtolower(trim($rel));
		$href = trim($href);
		$k = $rel.'|'.$href;
		$this->headLinks[$k] = ['rel'=>$rel, 'href'=>$href];
	}

	private function addHeadStyle($css)
	{
		$css = trim((string)$css);
		if ($css) $this->headStyles[] = $css;
	}

	private function addHeadScript($js)
	{
		$js = trim((string)$js);
		if ($js) $this->headScripts[] = $js;
	}

	private function addHeadRaw($html)
	{
		$html = trim((string)$html);
		if (!$html) return;
		$this->headRaw .= ($this->headRaw ? "\n" : '').$html;
	}

	private function addJsonLdBlock($json)
	{
		$json = trim((string)$json);
		if ($json) $this->jsonld[] = $json;
	}

	/* =======================
		BREADCRUMBS

		Define crumbs in a view's meta header with the INI array + pipe format:

			breadcrumb[] = "Home|/"
			breadcrumb[] = "Therapy Services|/services"
			breadcrumb[] = "Anxiety"        ; no pipe = current page (rendered as plain text)

		Output the visible trail anywhere in the body with {breadcrumbs}. The matching
		BreadcrumbList JSON-LD is generated automatically and injected into the <head>.
		Set the HTML separator once (e.g. in init.php):

			$App->view->setBreadcrumbsDelimiter('&gt;');
	======================= */

	/**
	 * Set the separator placed between breadcrumb links in the {breadcrumbs} HTML output.
	 *
	 * @param string $delimiter e.g. '&gt;' or '/'
	 * @return self
	 */
	public function setBreadcrumbsDelimiter($delimiter)
	{
		$this->breadcrumbsDelimiter = (string)$delimiter;
		return $this;
	}

	/**
	 * Register an ini file of site-wide meta defaults. Values are applied before each
	 * view's own {meta}...{endmeta} block, so anything a view sets overrides the default.
	 *
	 * Path resolution follows App::load() — a leading "/" is treated as absolute,
	 * anything else is resolved against BP."/app/config/".
	 *
	 * Supported keys mirror a view's meta header: standard keys (title, description,
	 * keywords, canonical, css, js, etc.) plus prefixed meta/link keys
	 * (property:og:*, name:twitter:*, http-equiv:*, link:*).
	 *
	 * @param string $path e.g. 'metadata-defaults.ini'
	 * @return self
	 */
	public function setDefaults($path)
	{
		$this->defaultsIniPath = (string)$path;
		return $this;
	}

	/**
	 * Load and apply the defaults file registered via setDefaults().
	 * Called from render() before the view's own meta header is parsed.
	 */
	private function applyMetaIniDefaults()
	{
		if (!$this->defaultsIniPath) return;

		$file = $this->defaultsIniPath;
		if (substr($file, 0, 1) !== '/') {
			$file = BP.'/app/config/'.$file;
		}

		if (!file_exists($file)) return;

		$values = parse_ini_file($file, false, INI_SCANNER_TYPED);
		if (!is_array($values)) return;

		$standardVars = ['title','description','keywords','canonical','modified','created','timezone','headHtml','indexing','cache','css','js','status','footer_controls','label'];

		foreach ($values as $key => $value) {
			if ($key === 'breadcrumb') {
				$this->setBreadcrumbsFromMeta($value);
				continue;
			}

			if (in_array($key, $standardVars, true)) {
				$this->addVar($key, $value);
				continue;
			}

			$this->addHeadMetaFromIniKey($key, $value);
		}
	}

	/**
	 * Parse breadcrumb meta entries ("Name|/url") into the internal crumb list.
	 *
	 * @param string|array $value single entry or array of "Name|/url" strings
	 * @return void
	 */
	private function setBreadcrumbsFromMeta($value)
	{
		$list = is_array($value) ? $value : [$value];
		$crumbs = [];

		foreach ($list as $entry) {
			$entry = trim((string)$entry);
			if ($entry === '') continue;

			$parts = explode('|', $entry, 2);
			$crumbs[] = [
				'name' => trim($parts[0]),
				'url'  => isset($parts[1]) ? trim($parts[1]) : ''
			];
		}

		// Home is implied: unless the first crumb already links to "/" (with a custom
		// label), prepend a default Home crumb so views don't have to repeat it.
		if (!empty($crumbs) && $crumbs[0]['url'] !== '/')
			array_unshift($crumbs, ['name' => 'Home', 'url' => '/']);

		$this->breadcrumbs = $crumbs;
	}

	private function siteBaseUrl()
	{
		$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
		$scheme = $_SERVER['REQUEST_SCHEME'] ?? ($https ? 'https' : 'http');
		$host = $_SERVER['HTTP_HOST'] ?? '';
		return $scheme.'://'.$host;
	}

	/**
	 * Turn a crumb path into an absolute URL for JSON-LD. Leaves already-absolute URLs alone.
	 */
	private function breadcrumbAbsoluteUrl($path)
	{
		$path = trim((string)$path);
		if ($path === '') return '';
		if (preg_match('#^https?://#i', $path)) return $path;
		return rtrim($this->siteBaseUrl(), '/').'/'.ltrim($path, '/');
	}

	/**
	 * Resolve the current page URL, used as the JSON-LD item for the final (link-less) crumb.
	 */
	private function breadcrumbCurrentUrl()
	{
		global $App;

		if ($this->isset('canonical')) {
			$canonical = $this->resolvePlaceholders($this->vars['canonical']);
			if (!empty($canonical) && strpos($canonical, '{') === false) return $canonical;
		}

		if (isset($App->request->url->full)) return $App->request->url->full;

		return $this->siteBaseUrl().($_SERVER['REQUEST_URI'] ?? '/');
	}

	/**
	 * Build the visible breadcrumb trail that replaces {breadcrumbs} in the body.
	 * Returns '' when no crumbs are defined (so the tag simply disappears).
	 */
	private function buildBreadcrumbsHtml()
	{
		if (empty($this->breadcrumbs)) return '';

		$parts = [];
		foreach ($this->breadcrumbs as $crumb) {
			$safeName = htmlspecialchars((string) $crumb['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			if ($crumb['url'] !== '') {
				$safeUrl = htmlspecialchars((string) $crumb['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
				$parts[] = '<a href="'.$safeUrl.'">'.$safeName.'</a>';
			} else {
				$parts[] = $safeName;
			}
		}

		$delim = ' '.$this->breadcrumbsDelimiter.' ';
		return '<div id="breadcrumbs">'.implode($delim, $parts).'</div>';
	}

	/**
	 * Generate the BreadcrumbList JSON-LD from the crumb list and queue it for the <head>.
	 */
	private function addBreadcrumbsJsonLd()
	{
		if (empty($this->breadcrumbs)) return;

		$crumbs = array_values($this->breadcrumbs);
		$count = count($crumbs);
		$items = [];

		foreach ($crumbs as $i => $crumb) {
			$entry = [
				'@type' => 'ListItem',
				'position' => $i + 1,
				'name' => $crumb['name']
			];

			$url = $crumb['url'];
			if ($url === '' && $i === $count - 1)
				$url = $this->breadcrumbCurrentUrl();

			if ($url !== '')
				$entry['item'] = $this->breadcrumbAbsoluteUrl($url);

			$items[] = $entry;
		}

		$data = [
			'@context' => 'https://schema.org',
			'@type' => 'BreadcrumbList',
			'itemListElement' => $items
		];

		$this->addJsonLdBlock(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
	}

	public function hasHeadMeta($attr, $key) { return isset($this->headMeta[strtolower($attr).'|'.$key]); }

	public function getHeadMeta($attr, $key)
	{
		$k = strtolower($attr).'|'.$key;
		return isset($this->headMeta[$k]) ? $this->headMeta[$k]['content'] : null;
	}

	private function applyDefaults()
	{
		// og:type default
		if (!$this->hasHeadMeta('property', 'og:type'))
			$this->addHeadMeta('property', 'og:type', 'website');

		// og:title from title
		if ($this->isset('title') && !$this->hasHeadMeta('property', 'og:title'))
			$this->addHeadMeta('property', 'og:title', $this->vars['title']);

		// og:description from description
		if ($this->isset('description') && !$this->hasHeadMeta('property', 'og:description'))
			$this->addHeadMeta('property', 'og:description', $this->vars['description']);

		// Resolve URL for og:url
		if (!$this->hasHeadMeta('property', 'og:url')) {

			if ($this->isset('canonical')) {
				$url = $this->vars['canonical'];
			} else {
				$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
				$scheme = $https ? 'https' : 'http';
				$host = $_SERVER['HTTP_HOST'] ?? '';
				$uri = $_SERVER['REQUEST_URI'] ?? '/';
				$url = $scheme.'://'.$host.$uri;
			}

			$this->addHeadMeta('property', 'og:url', $url);
		}
	}

	private function resolvePlaceholders($value)
	{
		global $App;

		if (!is_string($value) || strpos($value, '{') === false) return $value;

		$url = isset($App->request->url->full) ? $App->request->url->full : '';
		$site = isset($App->request->url->protocolhost) ? $App->request->url->protocolhost : '';
		$canonical = $this->isset('canonical') ? $this->vars['canonical'] : $url;
		$image = $this->getHeadMeta('property', 'og:image');
		if (!$image && $this->isset('og:image')) $image = $this->vars['og:image'];

		$map = [
			'{title}' => $this->vars['title'] ?? '',
			'{description}' => $this->vars['description'] ?? '',
			'{url}' => $url,
			'{site}' => $site,
			'{canonical}' => $canonical,
			'{image}' => $image ?? ''
		];

		return strtr($value, $map);
	}

	private function buildHeadOutput()
	{
		global $App;

		$lines = [];

		// title
		if ($this->isset('title')) {
			$title = $this->resolvePlaceholders($this->vars['title']);
			$lines[] = "<title>".$this->e($title)."</title>";
		}

		// description
		if ($this->isset('description')) {
			$desc = $this->resolvePlaceholders($this->vars['description']);
			$lines[] = "<meta name=\"description\" content=\"".$this->e($desc)."\">";
		}

		// keywords
		if ($this->isset('keywords')) {
			$kw = $this->resolvePlaceholders($this->vars['keywords']);
			$lines[] = "<meta name=\"keywords\" content=\"".$this->e($kw)."\">";
		}

		// canonical: explicit > accessed url
		if ($this->isset('canonical')) {
			$this->addHeadLink('canonical', $this->vars['canonical']);
		} elseif (isset($App->request->url->full)) {
			$this->addHeadLink('canonical', $App->request->url->full);
		}

		// links
		foreach ($this->headLinks as $l) {
			$href = $this->resolvePlaceholders($l['href']);
			$lines[] = "<link rel=\"".$this->e($l['rel'])."\" href=\"".$this->e($href)."\">";
		}

		// meta tags
		foreach ($this->headMeta as $m) {
			$content = $this->resolvePlaceholders($m['content']);
			$lines[] = "<meta ".$this->e($m['attr'])."=\"".$this->e($m['key'])."\" content=\"".$this->e($content)."\">";
		}

		// compiled site stylesheet (built from $App->view->css in processMetaData)
		// Emitted before inline styles so per-page <style> blocks can override.
		if (!empty($this->vars['cssoutput'])) {
			$lines[] = $this->vars['cssoutput'];
		}

		// inline styles
		if (!empty($this->headStyles)) {
			$lines[] =
				"<style>\n\t".
				implode("\n\n\t", $this->headStyles).
				"\n\t</style>";
		}

		// JSON-LD
		foreach ($this->jsonld as $json) {
			$json = $this->resolvePlaceholders($json);
			$lines[] =
				"<script type=\"application/ld+json\">\n\t".
				$json.
				"\n\t</script>";
		}

		// inline scripts
		if (!empty($this->headScripts)) {
			$lines[] =
				"<script>\n\t".
				implode("\n\n\t", $this->headScripts).
				"\n\t</script>";
		}

		// raw head HTML
		if ($this->headRaw) {
			$lines[] = $this->resolvePlaceholders(rtrim($this->headRaw));
		}

		// legacy headHtml (kept last on purpose)
		if ($this->isset('headHtml')) {
			$hh = trim($this->vars['headHtml']);
			if ($hh) $lines[] = $this->resolvePlaceholders($hh);
		}

		// one tab indentation, no double-tab bugs
		return "\t".implode("\n\t", $lines)."\n";
	}

	/**
	 * Render views. Use .phtml file
	 *
	 * @param String $taView - path and filename.phtml to render
	 * @param Array $variables - variables to pass to view file
	 * @param Array $renderConfig - ['noPartials'=>true]
	 * @return void
	 **/
	public function render(string $taView, array $variables = [], $renderConfig = [])
	{
		$outputFiles = [];
		$searchFiles = [];
		$replaceTags = [];
		$searchTags = [];
		$httpCodesHeaders = ['301'=>'Moved Permanently', '302'=>'Found', '303'=>'See Other', '304'=>'Not Modified', '307'=>'Temporary Redirect', '308'=>'Permanent Redirect', '400'=>'Bad Request', '401'=>'Unauthorized', '403'=>'Forbidden', '404'=>'Not Found', '405'=>'Method Not Allowed'];

		$this->resetHeadBuckets();
		$this->applyMetaIniDefaults();

		# check for error page
		if (is_int($taView)) {
			header("HTTP/2 ".$taView." ".$httpCodesHeaders[$taView]);
			$this->metaData['_metaTitle'] = $httpCodesHeaders[$taView];
			if (key_exists($taView, $this->vars)) $taView = $this->vars['base_path'].$this->vars[$taView];
			else {
				$variables['errorCode'] = $taView;
				$variables['errorText'] = $httpCodesHeaders[$taView];
				$taView = $this->vars['base_path'].$this->vars['error_page'];
			}
		}

		if (!is_array($variables))
			throw new \Exception("variables passed needs to be inside an array. ['varname'=>'value].");

		if (empty($taView) or $taView == '.phtml') $taView = 'index.phtml';

		$fullPath = ($taView[0] == '/')? true:false;

		header('X-Frame-Options: SAMEORIGIN');
		if (isset($_SERVER['HTTPS']) and $_SERVER['HTTPS'] == 'on') header('Strict-Transport-Security: max-age=31536000');

		header('X-Content-Type-Options: nosniff');
		header('Referrer-Policy: same-origin');
		header('X-Frame-Options: sameorigin');
		header("Feature-Policy: vibrate 'self'; microphone 'self'; camera 'self'; notifications 'self'; gyroscope 'self'");
		header_remove("X-Powered-By");

		if (isset($this->vars['base_path']) and !$fullPath) {
			$realBase = realpath($this->vars['base_path']);
			$realView = realpath($this->vars['base_path'].$taView);
			if ($realBase !== false && $realView !== false && is_file($realView) && str_starts_with($realView, $realBase . DIRECTORY_SEPARATOR)) {
				$taView = $realView;
			} else {
				$taView = '';
			}
		}

		if ($taView === '' || file_exists($taView) === false) {
			header("HTTP/2 404 Not Found");
			$this->metaData['_metaTitle'] = "File Not Found";
			$taView = $this->vars['base_path'].$this->vars['404'];
		}

		// Keep head HTML assigned before render() — site-wide additions made from
		// app/routes.php (TrueAdmin's GTM + schema output, for example). Page-level
		// content appends to it, and buildHeadOutput() emits the lot.
		if (!isset($this->vars['headHtml'])) $this->vars['headHtml'] = '';

		// Read raw template source before execution so {partial:...} tags can only
		// come from the template itself and never from rendered user data.
		$rawTemplateSource = @file_get_contents($taView) ?: '';

		$renderIncludedFile = function (string $__viewFile, array $__vars): string {
			global $App;
			extract($__vars, EXTR_SKIP);
			ob_start();
			include $__viewFile;
			return (string) ob_get_clean();
		};

		$mergedVars = array_merge($this->vars['variables'], $variables, $this->metaData);
		$fileContents = $renderIncludedFile($taView, $mergedVars);

		# find the break point for the meta data
		$fileParts = explode("{endmeta}", $fileContents, 2);

		# if no {endmeta}, just use the file contents
		if (count($fileParts) == 1) {
			$fileParts[1] = $fileContents;
			unset($fileParts[0]);
		}

		$metaDataArray = null;

		if (isset($fileParts[0]) && isset($fileParts[1])) {

			$header = $fileParts[0];

			// {head}...{/head} (multiple)
			if (preg_match_all('/\{head\}(.*?)\{\/head\}/s', $header, $mm)) {
				foreach ($mm[1] as $block) $this->addHeadRaw($block);
				$header = preg_replace('/\{head\}(.*?)\{\/head\}/s', '', $header);
			}

			// {jsonld}...{/jsonld} (multiple)
			if (preg_match_all('/\{jsonld\}(.*?)\{\/jsonld\}/s', $header, $mm)) {
				foreach ($mm[1] as $block) $this->addJsonLdBlock($block);
				$header = preg_replace('/\{jsonld\}(.*?)\{\/jsonld\}/s', '', $header);
			}

			// {style}...{/style} (multiple)
			if (preg_match_all('/\{style\}(.*?)\{\/style\}/s', $header, $mm)) {
				foreach ($mm[1] as $block) $this->addHeadStyle($block);
				$header = preg_replace('/\{style\}(.*?)\{\/style\}/s', '', $header);
			}

			// {script}...{/script} (multiple)
			if (preg_match_all('/\{script\}(.*?)\{\/script\}/s', $header, $mm)) {
				foreach ($mm[1] as $block) $this->addHeadScript($block);
				$header = preg_replace('/\{script\}(.*?)\{\/script\}/s', '', $header);
			}

			$metaDataArray = parse_ini_string($header);

			if (is_array($metaDataArray))
			foreach ($metaDataArray as $metaKey=>$metaValue) {

				if ($metaKey == 'cache') $metaValue = ($metaValue == 1) ? true:false;

				// Breadcrumbs: collected into the crumb list, not emitted as meta tags
				if ($metaKey == 'breadcrumb') {
					$this->setBreadcrumbsFromMeta($metaValue);
					continue;
				}

				// Standard vars (stored as vars)
				if ($metaKey == 'title' || $metaKey == 'description' || $metaKey == 'keywords' || $metaKey == 'canonical' || $metaKey == 'modified' || $metaKey == 'created' || $metaKey == 'timezone' || $metaKey == 'headHtml' || $metaKey == 'indexing' || $metaKey == 'cache' || $metaKey == 'css' || $metaKey == 'js' || $metaKey == 'status' || $metaKey == 'footer_controls' || $metaKey == 'label') {
					$this->addVar($metaKey, $metaValue);
					continue;
				}

				// Everything else becomes a generated <meta ...> tag
				$this->addHeadMetaFromIniKey($metaKey, $metaValue);
			}

			// Queue the BreadcrumbList JSON-LD (if any crumbs were defined) for the <head>
			$this->addBreadcrumbsJsonLd();
		}

		if (isset($metaDataArray) && is_array($metaDataArray) and array_key_exists('indexing', $metaDataArray) and $metaDataArray['indexing'] == '')
			$this->vars['headHtml'] .= "\n".'<meta name="robots" content="noindex">'."\n";

		// List of time zones: https://www.w3schools.com/PHP/php_ref_timezones.asp
		if (isset($this->vars['modified'])) {

			if (isset($this->vars['timezone'])) {
				$modifiedDate = new \DateTime($this->vars['modified'], new \DateTimeZone($this->vars['timezone']));
				$modifiedDate->setTimezone(new \DateTimeZone('Europe/London'));
			} else $modifiedDate = new \DateTime($this->vars['modified']);

			$this->vars['modifiedRaw'] = $this->vars['modified'];
			header("Last-Modified: " . $modifiedDate->format("D, d M Y H:i:s")." GMT");
		} else {
			if (isset($this->vars['timezone'])) {
				$modifiedDate = new \DateTime(date("Y-m-d H:i:s",filemtime($taView)), new \DateTimeZone($this->vars['timezone']));
				$modifiedDate->setTimezone(new \DateTimeZone('Europe/London'));
			} else $modifiedDate = new \DateTime(date("Y-m-d H:i:s",filemtime($taView)));

			$this->vars['modifiedRaw'] = date("Y-m-d H:i:s",filemtime($taView));
			$this->vars['modified'] = $modifiedDate->format("D, d M Y H:i:s")." GMT";

			header("Last-Modified: " . $modifiedDate->format("D, d M Y H:i:s")." GMT");
		}

		$this->processMetaData(); # just process global meta data

		# if status in view is set but not to published it will return 404 page.
		if (isset($this->vars['status']) and $this->vars['status'] != 'published') {
			$this->vars['status'] = null;
			$this->render($this->vars['base_path'].$this->vars['404'], $variables);
		}

		# insert template into page if needed (only partials declared in the raw template source)
		if (is_array($renderConfig) and !isset($renderConfig['noPartials'])) {
			preg_match_all("/\{partial:([^\r\n}]+)}/", $rawTemplateSource, $outputArray);

			if (is_array($outputArray[1])) {
				$partialsBase = realpath(BP.'/app/views/_partials');
				$viewsBase = realpath(BP.'/app/views');

				foreach ($outputArray[1] as $partial) {
					if (str_contains($partial, "\0") || preg_match('#^[a-zA-Z][a-zA-Z0-9+\-.]*://#', $partial)) {
						throw new \Exception("Invalid partial path.");
					}

					if (isset($partial[0]) && $partial[0] === '/') {
						$resolvedPartial = realpath(BP.$partial);
						$allowedRoot = $viewsBase;
					} else {
						$resolvedPartial = realpath(BP.'/app/views/_partials/'.$partial);
						$allowedRoot = $partialsBase;
					}

					if ($allowedRoot === false || $resolvedPartial === false || !is_file($resolvedPartial) || !str_starts_with($resolvedPartial, $allowedRoot . DIRECTORY_SEPARATOR)) {
						throw new \Exception("Included partial not found: ".$partial);
					}

					$replaceTags[] = $renderIncludedFile($resolvedPartial, $mergedVars);
					$searchTags[] = "{partial:".$partial."}";
				}
			}

			if (is_array($outputArray[0])) {
				foreach ($outputArray[0] as $tag) {
					$replaceTags[] = '';
					$searchTags[] = $tag;
				}
			}
		}

		if (isset($outputArray) and is_array($outputArray[0])) {
			foreach ($outputArray[0] as $tag) {
				$replaceTags[] = '';
				$searchTags[] = $tag;
			}
		}

		# breadcrumbs HTML: {breadcrumbs} -> visible trail (empty string when no crumbs defined)
		$searchTags[] = '{breadcrumbs}';
		$replaceTags[] = $this->buildBreadcrumbsHtml();

		# controller-supplied placeholders (see replace())
		foreach ((array)($this->vars['replacements'] ?? []) as $tag => $html) {
			$searchTags[]  = (string)$tag;
			$replaceTags[] = (string)$html;
		}

		# {if name}…{else}…{endif} blocks, decided by the replace() values (see conditionals())
		if (isset($fileParts[1]))
			$fileParts[1] = self::conditionals($fileParts[1], (array)($this->vars['replacements'] ?? []));

		# find and replace special tags
		if (isset($fileParts[1]))
			$fileParts[1] = str_replace($searchTags, $replaceTags, $fileParts[1]);

		if (!$this->vars['cache']) {
			header('Expires: '.gmdate("D, d M Y H:i:s", strtotime("-4 hours")).' GMT');
			header_remove("Pragma");
			header("Pragma: no-cache");
			header_remove("Cache-Control");
			header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
		} else {
			header_remove("Pragma");
			header('Cache-Control: max-age=3600, public'); # 1 hour
			header('Expires: '.gmdate("D, d M Y H:i:s", strtotime("+1 hour")).' GMT');
		}

		if (isset($fileParts[1])) $this->metaData['_html'] = $fileParts[1];
		elseif (isset($fileParts[0])) $this->metaData['_html'] = $fileParts[0];
		else $this->metaData['_html'] = '';

		$this->vars['html'] = $this->metaData['_html'];

		$stylesHTML = $this->moveStyleTags($this->vars['html']);

		$this->vars['html'] = $stylesHTML->html;

		extract($this->metaData, EXTR_SKIP);
		extract($this->vars['variables'], EXTR_SKIP);
		extract($variables, EXTR_SKIP);
		global $App;

		if (!empty($stylesHTML->styles))
			$App->view->headHtml = $App->view->headHtml ."\n".$this->vars['styles']."\n<style>".$stylesHTML->styles."</style>\n\n";

		// generate an ETag
		$etag1 = md5_file($this->vars['layout']);
		$etag2 = $this->vars['html']? md5($this->vars['html']):'';
		$etag = $etag1.$etag2? md5($etag1.$etag2):'';

		if (!empty($etag))
			header("ETag: \"$etag\"");

		// Step 3: Check if the ETag matches the client's request
		if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === "\"$etag\"") {
			header("HTTP/1.1 304 Not Modified");
			exit;
		}

		// Apply automatic defaults (og:*, urls, etc.)
		$this->applyDefaults();

		// Build head output now that everything is known (meta, moved styles, etc.)
		$this->vars['headOutput'] = $this->buildHeadOutput();

		if (isset($this->vars['layout'])) {
			require_once $this->vars['layout'];
			die();
		}
		else {
			echo $this->metaData['_html'];
			die();
		}
	}

	public function error(int $type)
	{
		switch ($type) {
			case 404:
				header("HTTP/2 404 Not Found");
				$this->render($this->vars['404']);
			break;

			case 401:
				header("HTTP/2 401 Unauthorized");
				$this->render($this->vars['401']);
			break;

			case 403:
				header("HTTP/2 401 Forbidden");
				$this->render($this->vars['403']);
			break;
		}
	}

	private function processMetaData($metaData = null)
	{
		if ($metaData == null) $metaData = [];

		$css = [];
		$js = [];

		if (isset($this->vars['css'])) $css = explode(',',trim($this->vars['css']));
		if (isset($this->vars['js'])) $js = explode(',',trim($this->vars['js']));

		// Breadcrumbs are handled by the breadcrumb[] meta + {breadcrumbs} tag system
		// (see setBreadcrumbsFromMeta / buildBreadcrumbsHtml / addBreadcrumbsJsonLd).

		if (isset($metaData['css'])) $css = array_merge($css, explode(',',trim($metaData['css'])));
		if (isset($metaData['js'])) $js = array_merge($js, explode(',',trim($metaData['js'])));

		$css = $this->processAssetsPaths($css);
		$js = $this->processAssetsPaths($js);

		if (is_array($js)) {
			$this->metaData['_js'] = $this->buildJSFile($js);
			$this->vars['jsoutput'] = $this->metaData['_js'];
		}

		if (is_array($css)) {
			$this->metaData['_css'] = $this->buildCSSFile($css);
			$this->vars['cssoutput'] = $this->metaData['_css'];
		}
	}

	private function processAssetsPaths($list)
	{
		$assetList = [];

		foreach($list as $value)
		{
			if (isset($value)) $value = trim($value);

			if(strtok($value, '/') == 'vendor' OR strtok($value, '/') == 'app') $assetList[] = BP.rtrim($value, '/');
			elseif( strpos($value, '://') === false and !empty($value) and strpos($value, '*') === false) $assetList[] = $_SERVER['DOCUMENT_ROOT'].$value;
			elseif(!empty($value)) $assetList[] = $value;
		}

		return $assetList;
	}

	private function buildCSSFile(array $cssList)
	{
		$firstPartFilename = $this->generateFileHash($cssList);

		$cssCachePath = $this->vars['assets_path'].'css/cache/';
		$cssCacheRootPath = $this->vars['base_assets_path'].'css/cache/';

		if (!empty($firstPartFilename))
		{
			$cacheFilename = $firstPartFilename.'.css';

			if (file_exists($cssCachePath.$cacheFilename))
				return '<link rel="stylesheet" href="'.$cssCachePath.$cacheFilename.'">'."\n";

			else {
				if (in_array('.scss', $cssList) !== false) $TAscss = new \True\SCSS;

				$cachedStr = '';

				foreach ($cssList as $file)
				{
					if (substr($file, strrpos($file, '.') + 1) == 'css') {
						if (file_exists($file)) $cachedStr .= file_get_contents($file);
					}
					elseif (substr($file, strrpos($file, '.') + 1) == 'scss')
					{
						if (file_exists($file)) $cachedStr .= $TAscss->compile( file_get_contents($file) );
					}
				}

				$cachedStrMin = \True\CSSMini::process($cachedStr);

				file_put_contents($cssCacheRootPath.$cacheFilename, $cachedStrMin);

				return '<link rel="stylesheet" href="'.$cssCachePath.$cacheFilename.'">'."\n";
			}
		}
	}

	private function buildJSFile(array $jsFiles)
	{
		$cacheFilename = $this->generateFileHash($jsFiles);

		$jsCachePath = $this->vars['assets_path'].'js/cache/'.$cacheFilename.'.js';
		$jsCacheRootPath = $this->vars['base_assets_path'].'js/cache/'.$cacheFilename.'.js';

		$jsScripts = '';
		$cachedJSStr = '';

		if ($cacheFilename === false OR file_exists($jsCacheRootPath)) {
			if (is_array($jsFiles))
			foreach ($jsFiles as $file) {
				if (strpos($file, '://') !== false OR strpos($file, '*') !== false) {
					$file = str_replace('*', '', $file);
					$jsScripts .= '<script src="'.$file.'"></script>'."\n";
				}
			}

			if ($cacheFilename !== false) $jsScripts .= '<script src="'.$jsCachePath.'"></script>'."\n";

			return $jsScripts;
		}
		else {
			foreach ($jsFiles as $file) {

				if (substr($file, strrpos($file, '.') + 1) == 'js')
				{
					if (strpos($file, '://') !== false OR strpos($file, '*') !== false) $cdnFiles[] = $file;
					else if(file_exists($file)) $cachedJSStr .= file_get_contents($file)."\n";
				}
			}

			if (isset($cdnFiles))
			foreach($cdnFiles as $file) {
				$file = str_replace('*', '', $file);
				$jsScripts .= '<script src="'.$file.'"></script>'."\n";
			}

			if (!empty($cachedJSStr)) {
				$cachedJSStrMin = \True\JSMin::process($cachedJSStr);

				if(empty($cachedJSStrMin) and !empty($cachedJSStr)) $cachedJSStrMin = $cachedJSStr;

				file_put_contents($jsCacheRootPath, $cachedJSStrMin);

				$jsScripts .= '<script src="'.$jsCachePath.'"></script>'."\n";
			}
		}
		return $jsScripts;
	}

	/**
	 * get the contents of the files, combine them, and return the hash
	 *
	 * @param array $files - ['file/path/filename.ext', 'file/path/filename.ext']
	 * @return string - file contacts hash
	 * @author Daniel Baldwin
	 **/
	private function generateFileHash($files)
	{
		$content = '';

		foreach ($files as $file) {
			if (strpos($file, '://') === false)
				$content .= file_get_contents($file);
		}
		
		if (empty($content))
			return false;
		else
			return md5($content);
	}
	
	function moveStyleTags($html) 
	{
		if (empty($html)) {
			return ['styles' => '', 'html' => $html];
		}

		// Suppress DOMDocument warnings
		libxml_use_internal_errors(true);

		// Use placeholders for script tags to prevent DOMDocument from altering them
		$scriptPlaceholder = '###SCRIPT###';
		$scripts = [];
		// The index is closed with a marker: an open-ended "###SCRIPT###1"
		// is also the start of "###SCRIPT###10", so once a page had more
		// than ten script blocks the restore below put block 1 (plus a
		// stray "0") where block 10 belonged and block 10 never ran.
		$htmlWithoutScripts = preg_replace_callback('/<script\b[^>]*>([\s\S]*?)<\/script>/i', function ($matches) use (&$scripts, $scriptPlaceholder) {
			$scripts[] = $matches[0];
			return $scriptPlaceholder . (count($scripts) - 1) . '###';
		}, $html);

		// Create a new DOMDocument instance
		$dom = new \DOMDocument('1.0', 'UTF-8');
		
		$dom->loadHTML('<?xml encoding="UTF-8"><html><body>' . $htmlWithoutScripts . '</body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

		// Collect all style tags in an array
		$stylesArray = [];
		$styleTags = $dom->getElementsByTagName('style');
		while ($styleTags->length > 0) {
			$styleTag = $styleTags->item(0);
			$stylesArray[] = $styleTag->nodeValue;
			$styleTag->parentNode->removeChild($styleTag);
		}

		// Save the HTML content back to a variable without the style tags
		$body = $dom->getElementsByTagName('body')->item(0);
		$htmlContentWithoutStyles = $dom->saveHTML($body);

		// Remove the enclosing <body> tags
		$cleanedHTML = str_replace(['<body>', '</body>'], '', $htmlContentWithoutStyles);

		// Restore the script tags that were temporarily removed
		foreach ($scripts as $index => $scriptTag) {
			$cleanedHTML = str_replace($scriptPlaceholder . $index . '###', $scriptTag, $cleanedHTML);
		}
		
		return (object)[
			'styles' => implode("\n\n", $stylesArray),
			'html' => $cleanedHTML
		];
	}
	
	/**
	 * create bread crumbs for site
	 * 
	 * By default it uses the filename to build the breadcrum link text. If you want custom link text for a page, use the meta data section of the page to set it and add "true" as the boolean second value passed to the function. See below for format.
	 * 
	 * linkText = "Page Link Text"
	 *
	 * @param string $sep the separator between pages
	 * @return string html
	 * @author Daniel Baldwin
	 */
	public static function getBreadcrumbs($sep='&#x279D;')
	{
		$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);

		$str = '';
		$linkURL = '';

		$pagesList = explode('/',ltrim($path, "/"));

		$viewsRoot = realpath(BP."/app/views");
		$c = count($pagesList);
		for ($i=0; $i < $c; $i++) {
			unset($linkText);

			$page = array_shift($pagesList);
			if ($page === '' || $page === '.' || $page === '..') continue;
			
			$linkURL .= "/$page";
			
			$fullFilePath = realpath(BP."/app/views$linkURL.phtml");
			
			# find the break point for the meta data
			if ($viewsRoot !== false && $fullFilePath !== false && is_file($fullFilePath) && str_starts_with($fullFilePath, $viewsRoot . DIRECTORY_SEPARATOR)) {
				$fileParts = explode("{endmeta}", file_get_contents($fullFilePath), 2);
				
				if (isset($fileParts[0]))  # does the template have meta data
					$metaDataArray = parse_ini_string($fileParts[0]);
				
				if (isset($metaDataArray['linkText']))
					$linkText = $metaDataArray['linkText'];
				elseif (isset($metaDataArray['title']))
					$linkText = $metaDataArray['title'];
			}

			if (!isset($linkText))
				$linkText = self::ucwordss(str_replace('-',' ',$page), ["is", "to", "the", "for"]);				

			$safeLinkText = htmlspecialchars((string) $linkText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$safeLinkUrl = htmlspecialchars($linkURL, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

			if ($i+1 == $c) # last one
				$str .= ' '.$sep.' '.$safeLinkText;
			else
				$str .= ' '.$sep.' <a href="'.$safeLinkUrl.'">'.$safeLinkText.'</a>';
		}

		$indexFileParts = explode("{endmeta}", file_get_contents(BP."/app/views/index.phtml"), 2);
				
		if (isset($indexFileParts[0]))  # does the template have meta data
			$metaDataArray = parse_ini_string($indexFileParts[0]);
		
		if (isset($metaDataArray['linkText']))
			$linkText = $metaDataArray['linkText'];
		else
			$linkText = 'Home';

		return '<a href="/">'.$linkText.'</a>'.$str;
	}
	
	/**
	 * Build Navigation
	 *
	 * @param json string $propsStr {"ul_class":"className", "ul_id":"ulId", "select_class":"sel", "wrapper":"none|ul"}
	 * @return string
	 * @author Daniel Baldwin
	 */
	public static function nav($propsStr = null)
	{
		if ($propsStr != null)
			$props = json_decode($propsStr, true);
		
		if (!isset($props['wrapper'])) 
			$props['wrapper'] = 'ul';
		
		$html = '';
		
		$viewsPath = rtrim($GLOBALS['controller'], 'controller.php').'views';
		
		# get list of files in view dir
		$list = array_diff(scandir($viewsPath), array('..', '.', '_parts'));

		# sort files if needed
		if(isset($props['sort']))
		{
			$listSorted = explode(',', $props['sort']);
			array_walk($listSorted, function(&$value) { $value .= '.html'; });
			$list = $listSorted;
		}
		
		# check if wrapper property is set
		if($props['wrapper'] == 'ul')
		{
			$html = '<ul';
			if(isset($props['ul_class'])) $html .= ' class="'.$props['ul_class'].'"';
			if(isset($props['ul_id'])) $html .= ' id="'.$props['ul_id'].'"';
			$html .= '>';
		}
				
		foreach($list as $file)
		{
			if(strpos($file, '.html'))
			{
				# remove .html from file name to get path
				$path = str_replace('.html', '', $file);
				
				# read the file into lines
				if(file_exists($viewsPath.'/'.$file))
					$lines = file($viewsPath.'/'.$file);
										
				$j = 0;
				# loop and get meta data needed
				if(isset($lines))
				foreach($lines as $line)
				{
					if(strpos($line,'#not_in_nav:') !== false)
					{
						$meta['not_in_nav'] = true;
					}
					
					if(strpos($line,'#link_text:') !== false)
					{
						$viewParts = explode(':',$line,2);
						$meta['link_text'] = trim($viewParts[1]);
					}
					
					if($j > 9) break;
					$j++;
				}
				
				# build link is not in nav is not set
				if(!isset($meta['not_in_nav'])) 
				{
					if($props['wrapper'] == 'ul')
						$html .= '<li>';
					
					$html .= '<a href="/'.$path.'"';
					
					if(isset($props['select_class']))
					{
						if($_SERVER["REQUEST_URI"] == '/'.$path)
							$html .= ' class="'.$props['select_class'].'"';
					}
					
					if(isset($meta['link_text']))
						$html .= '>'.$meta['link_text'].'</a>';	
					else
						$html .= '>'.ucwords($path).'</a>';
					
					if($props['wrapper'] == 'ul')
						$html .= '</li>';
				}	
			} 
			unset($meta, $lines);
		}

		if ($props['wrapper'] == 'ul')
			$html .= '</ul>';
		
		return $html;
	}
	
	# $additionalString should start with an '&' like &key=value
	/**
	 * A pagination method for displaying page numbers for a list of records.
	 *
	 * @param int $rowCount, total records available
	 * @param int $perPage, how many records per page
	 * @param int $pageRange, number of pages to display at a time
	 * @param int $rangeLimit, not used anymore
	 * @param int $page, the current page to be displayed
	 * @param bool $return, true|false if to return the html or echo it
	 * @param string $additionalString, additional text on end of query string of page links.
	 * @return string HTML with links to all the page numbers needed.
	 * @author Dan Baldwin
	 */
	public function pageNumbers($rowCount, $perPage, $pageRange, $rangeLimit, $page, $return=false, $additionalString='')
	{
		if($page == null OR $page == 0) $page = 1;
		if(!$perPage) $perPage = 100;
		if($page == 1) $pageRange = $pageRange + 2;
		$totalPages = ceil($rowCount/$perPage);
		$rangeLimit = ceil($pageRange/2);
		$output = '';

		$output .= '
		<div class="Pages">
			<div class="Paginator"> <b>Pages</b>
			';

		if($page > $rangeLimit)
			$output .= "<a href='$PHP_SELF?page=1".$additionalString."' class='Prev'>&lt; First</a>
			<span class='break'>...</span>
			"; 
			
			

		for($pageCounter=1; $pageCounter <= $totalPages; $pageCounter++)
		{
			if($pageCounter > $page - $rangeLimit AND $pageCounter < $page + $rangeLimit)
			{
				if($page == $pageCounter)
					$output .= "<span class='this-page'>$pageCounter</span>
						";
				else
				{
					if($totalPages != 1)
						$output .= "<a href='$PHP_SELF?page=$pageCounter".$additionalString."'>$pageCounter</a>
						";
				}
			}
		}

		if($totalPages > $page + $pageRange)
			$output .= "<span class='break'>...</span>
			"; 

		if($page < $totalPages - $rangeLimit AND $totalPages > $rangeLimit)
			$output .= "<a href='$PHP_SELF?page=$totalPages".$additionalString."' class='Next'>Last &gt;</a>
			"; 
		//status=$status&amp; <- removed 2007-03-26

		$output .= "
			</div>
		</div>
		";
		if($rowCount>1)
		{
			if($return) return $output;
			else echo $output;
		}
	}
	
	/**
	 * sideSelect - used by the sidebar.tpl in an <a> tag so the link will be highlighted when the user is on that page.
	 * Example: <a href=""<?=$TA->sideSelect('articles')?>>Link</a>
	 *
	 * @param string $item should match the string in the $subpg variable on the page.
	 * @return string class to apply selected style.
	 * @author Dan Baldwin
	 */
	static function sideSelect($item)
	{
		return ($GLOBALS['subpg']==$item? ' class="sideCurr"':'');
	}
	
	/**
	 * sidebarItem - 
	 *
	 * @param string $title Title of link
	 * @param string $url Link
	 * @param string $subPage Subpage tag
	 * @param string $img Image for link located in the local images folder for the module
	 * @param string $permission Permission tag if it needs to have restricted access.
	 * @return void Echos out the results.
	 * @author Dan Baldwin
	 */
	public static function sidebarItem($title, $url, $img, $subPage=null, $permission=null)
	{
		if(!strstr($img,'/')) $img = 'views/images/'.$img;
		if($permission)
		{
			
			echo '<a href="'.$url.'"><img src="'.$img.'" width="16" height="16"/> '.$title.'</a>';
			
		}
		else echo '<a href="'.$url.'"><img src="'.$img.'" width="16" height="16"/> '.$title.'</a>';
	}

	/**
	 * add section action to menu
	 *
	 * @param array $args ['title'=>'', 'icon'=>'just the file name', 'onclick'=>'']
	 * @return void
	 * @author Daniel Baldwin - danb@truecastdesign.com
	 **/
	public function addSectionAction($values)
	{
		$this->vars['section_action'][] = (object) $values;
	}

	public function getSectionActions()
	{
		global $TAConfig;

		$str = '';
		
		if(is_object($this->vars['section_action'][0]))
		foreach($this->vars['section_action'] as $action)
		{
			$str .= '<li'.(isset($action->onclick)? ' onclick="'.$action->onclick.'"':'').'><a href="javascript:;">'.(isset($action->icon)? '<img src="/modules/'.$TAConfig->controlling_module.'/assets/images/'.$action->icon.'">':'').$action->title.'</a></li>';
		}
		return $str;
	}

	public function hasActions()
	{
		#print_r($this->vars['section_action']);
		if(is_object($this->vars['section_action'][0]))
			return true;
		else
			return false;
	}
	
	/**
	 * version - Check to see if the version required is available. The var $str should contain needed version. Will return true or false if sent a version else it will return current version.
	 *
	 * @param string $str 
	 * @return string|bool version number of TrueAdmin if you don't send it a version or true|false if the version sent is >= to TrueAdmin version.
	 * @author Dan Baldwin
	 */
	public function version($str=null)
	{
		if ($str) {
			if($str >= self::$version) return true;
			else return false;
		}
		else return self::$version;
	}

	/**
	 * uppercase words with ignore list
	 *
	 * @param string - words you want changed
	 * @param array - list of words you want ignored
	 * @return void
	 * @author Daniel Baldwin - danb@truecastdesign.com
	 **/
	private static function ucwordss($str, $exceptions)
	{
		$out = "";
		foreach (explode(" ", $str) as $word) {
			$out .= (!in_array($word, $exceptions)) ? strtoupper($word[0]) . substr($word, 1) . " " : $word . " ";
		}
		return rtrim($out);
	}
}
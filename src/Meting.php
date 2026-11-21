<?php
namespace Metowolf;
use DOMDocument;
use DOMElement;
use DOMXPath;

class Meting
{
	const VERSION = '1.6.3';

	public $raw;
	public $data;
	public $info;
	public $error;
	public $status;
	public $temp = array();

	public $server;
	public $proxy = null;
	public $format = false;
	public $header;

	public function __construct($value = 'netease')
	{
		$this->site($value);
	}

	public function site($value)
	{
		$this->server = self::isSupported($value) ? $value : 'netease';
		$this->header = $this->curlset();

		return $this;
	}

	public static function getSupportedPlatforms()
	{
		return array('netease', 'tencent', 'kugou', 'kuwo');
	}

	public static function isSupported($value)
	{
		return in_array($value, self::getSupportedPlatforms(), true);
	}

	private function requireSupportedPlatform()
	{
		if (!self::isSupported($this->server)) {
			throw new \InvalidArgumentException('Unsupported music platform.');
		}

		return $this->server;
	}

	public function cookie($value)
	{
		$this->header['Cookie'] = $value;

		return $this;
	}

	public function format($value = true)
	{
		$this->format = $value;

		return $this;
	}

	public function proxy($value)
	{
		$this->proxy = $value;

		return $this;
	}

	protected function exec($api, $clear = false)
	{
		if (isset($api['encode'])) {
			$api = call_user_func_array(array($this, $api['encode']), array($api));
		}
		$body = isset($api['body']) ? $api['body'] : null;
		if ($api['method'] == 'GET' && $body) {
			$api['url'] .= '?'.http_build_query($body, '', '&', PHP_QUERY_RFC3986);
		}

		$this->curl($api['url'], $api['method'] == 'GET' ? null : $body, 0, $clear);

		if (!$this->format) {
			return $this->raw;
		}

		$this->data = $this->raw;
		if (isset($api['decode'])) {
			$this->data = call_user_func_array(array($this, $api['decode']), array($this->data));
		}
		if (isset($api['format'])) {
			$this->data = $this->clean($this->data, $api['format']);
		}

		return $this->data;
	}

	protected function curl($url, $payload = null, $headerOnly = 0, $clear = false)
	{
		$headers = $this->header;
		if ($this->server === 'kugou' && parse_url($url, PHP_URL_SCHEME) !== 'https') {
			unset($headers['Cookie']);
		}
		$header = array_map(function ($k, $v) {
			return $k.': '.$v;
		}, array_keys($headers), $headers);

		$curl = curl_init();
		if (!is_null($payload)) {
			curl_setopt($curl, CURLOPT_POST, 1);
			curl_setopt($curl, CURLOPT_POSTFIELDS, is_array($payload) ? http_build_query($payload) : $payload);
		}
		curl_setopt($curl, CURLOPT_HEADER, $headerOnly);
		curl_setopt($curl, CURLOPT_TIMEOUT, 15);
		curl_setopt($curl, CURLOPT_ENCODING, 'gzip');
		curl_setopt($curl, CURLOPT_IPRESOLVE, 1);
		curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
		if (DIRECTORY_SEPARATOR === '\\' && defined('CURLSSLOPT_NATIVE_CA') && defined('CURLOPT_SSL_OPTIONS') && !ini_get('curl.cainfo')) {
			curl_setopt($curl, constant('CURLOPT_SSL_OPTIONS'), constant('CURLSSLOPT_NATIVE_CA'));
		}
		curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
		curl_setopt($curl, CURLOPT_URL, $url);
		curl_setopt($curl, CURLOPT_HTTPHEADER, $header);
		if ($clear) {
			curl_setopt($curl, CURLOPT_HTTPHEADER, array('Accept: application/json','User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/117.0.0.0 Safari/537.36 Edg/117.0.2045.47'));
		}
		if ($this->proxy) {
			curl_setopt($curl, CURLOPT_PROXY, $this->proxy);
		}
		for ($i = 0; $i < 3; $i++) {
			$this->raw = curl_exec($curl);
			$this->info = curl_getinfo($curl);
			if (strpos($url, 'https://wwwapi.kugou.com/play/songinfo?') === 0) {
				// The signed query contains the user's login token.
				$this->info['url'] = 'https://wwwapi.kugou.com/play/songinfo';
			}
			$this->error = curl_errno($curl);
			$this->status = $this->error ? curl_error($curl) : '';
			if (!$this->error) {
				break;
			}
		}
		curl_close($curl);

		return $this;
	}

	protected function pickup($array, $rule)
	{
		$t = explode('.', $rule);
		foreach ($t as $vo) {
			if (!isset($array[$vo])) {
				return array();
			}
			$array = $array[$vo];
		}

		return $array;
	}

	protected function clean($raw, $rule)
	{
		if ($rule === 'album_kuwo') {
			return json_encode($raw ? $this->format_album_kuwo($raw) : array());
		}
		$raw = json_decode($raw, true);
		$formatter = 'format_'.$this->server;
		if ($rule === 'song_kuwo') {
			$formatter = 'format_song_kuwo';
			if (isset($raw['data'])) {
				$raw = $raw['data'];
			}
		} elseif ($rule !== '') {
			$raw = $this->pickup($raw, $rule);
		}
		if (!is_array($raw) || !$raw) {
			return '[]';
		}
		if (!array_key_exists(0, $raw)) {
			$raw = array($raw);
		}
		$result = array();
		foreach ($raw as $song) {
			if (is_array($song)) {
				$track = $this->$formatter($song);
				if (isset($track['id']) && $track['id'] !== '') {
					$result[] = $track;
				}
			}
		}

		return json_encode($result);
	}

	public function search($keyword, $option = null)
	{
		switch ($this->requireSupportedPlatform()) {
			case 'netease':
				$api = array(
					'method'	=> 'POST',
					'url'		=> 'https://music.163.com/api/cloudsearch/pc',
					'body'		=> array(
						's'			=> $keyword,
						'type'		=> isset($option['type']) ? $option['type'] : 1,
						'limit'		=> isset($option['limit']) ? $option['limit'] : 30,
						'total'		=> 'true',
						'offset'	=> isset($option['page']) && isset($option['limit']) ? ($option['page'] - 1) * $option['limit'] : 0,
					),
					'encode'	=> 'netease_EAPI',
					'format'	=> 'result.songs',
				);
			break;

			case 'tencent':
				$api = array(
					'method'	=> 'GET',
					'url'		=> 'https://c.y.qq.com/soso/fcgi-bin/search_for_qq_cp',
					'body'		=> array(
						'format'	=> 'json',
						'p'			=> isset($option['page']) ? $option['page'] : 1,
						'n'			=> isset($option['limit']) ? $option['limit'] : 30,
						'w'			=> $keyword,
					),
					'format'	=> 'data.song.list',
				);
				if (!$this->format) {
					$api['url'] = 'https://c.y.qq.com/soso/fcgi-bin/client_search_cp';
					$api['body'] += array('aggr' => 1, 'lossless' => 1, 'cr' => 1, 'new_json' => 1);
				}
			break;

			case 'kugou':
				$api = array(
					'method'	=> 'GET',
					'url'		=> 'http://mobilecdn.kugou.com/api/v3/search/song',
					'body'		=> array(
						'api_ver'	=> 1,
						'area_code'	=> 1,
						'correct'	=> 1,
						'pagesize'	=> isset($option['limit']) ? $option['limit'] : 30,
						'plat'		=> 2,
						'tag'		=> 1,
						'sver'		=> 5,
						'showtype'	=> 10,
						'page'		=> isset($option['page']) ? $option['page'] : 1,
						'keyword'	=> $keyword,
						'version'	=> 8990,
					),
					'format'	=> 'data.info',
				);
			break;

			case 'kuwo':
				$api = array(
					'method'	=> 'GET',
					'url'		=> 'https://www.kuwo.cn/search/searchMusicBykeyWord',
					'body'		=> array(
						'all'		=> $keyword,
						'pn'		=> isset($option['page']) ? max(0, $option['page'] - 1) : 0,
						'rn'		=> isset($option['limit']) ? $option['limit'] : 30,
						'vipver'	=> 1,
						'client'	=> 'kt',
						'ft'		=> 'music',
						'cluster'	=> 0,
						'strategy'	=> 2012,
						'encoding'	=> 'utf8',
						'rformat'	=> 'json',
						'mobi'		=> 1,
						'issubtitle'=> 1,
						'show_copyright_off'=> 1,
					),
					'format'	=> 'abslist',
				);
			break;
		}

		return $this->exec($api);
	}

	public function song($id)
	{
		$clear = false;
		switch ($this->requireSupportedPlatform()) {
			case 'netease':
				$api = array(
					'method'=> 'POST',
					'url'	=> 'https://music.163.com/api/v3/song/detail/',
					'body'	=> array(
						'c'		=> '[{"id":'.$id.',"v":0}]',
					),
					'encode'=> 'netease_EAPI',
					'format'=> 'songs',
				);
			break;

			case 'tencent':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://c.y.qq.com/v8/fcg-bin/fcg_play_single_song.fcg',
					'body'	=> array(
						'songmid'	=> $id,
						'platform'	=> 'yqq',
						'format'	=> 'json',
					),
					'format'=> 'data',
				);
			break;

			case 'kugou':
				$api = array(
					'method'=> 'POST',
					'url'	=> 'http://m.kugou.com/app/i/getSongInfo.php',
					'body'	=> array(
						'cmd'	=> 'playInfo',
						'hash'	=> $id,
						'from'	=> 'mkugou',
					),
					'format'=> '',
				);
			break;

			case 'kuwo':
				$clear = true;
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://datacenter.kuwo.cn/d.c',
					'body'	=> array(
						'ids'	=> $id,
						'fpay'	=> 1,
						'isdownload'=> 1,
						'nation'=> 1,
						'cmkey'	=> 'plist_pl2012',
						'resenc'=> 'utf8',
						'force'	=> 'no',
						'ft'	=> 'music',
						'cmd'	=> 'query',
					),
					'format'=> 'song_kuwo',
				);
			break;
		}
		return $this->exec($api, $clear);
	}

	public function album($id)
	{
		switch ($this->requireSupportedPlatform()) {
			case 'netease':
				$api = array(
					'method'=> 'POST',
					'url'	=> 'https://music.163.com/api/v1/album/'.$id,
					'body'	=> array(
						'total'			=> 'true',
						'offset'		=> '0',
						'id'			=> $id,
						'limit'			=> '1000',
						'ext'			=> 'true',
						'private_cloud'	=> 'true',
					),
					'encode'=> 'netease_EAPI',
					'format'=> 'songs',
				);
			break;

			case 'tencent':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://c.y.qq.com/v8/fcg-bin/fcg_v8_album_detail_cp.fcg',
					'body'	=> array(
						'albummid'	=> $id,
						'platform'	=> 'mac',
						'format'	=> 'json',
						'newsong'	=> 1,
					),
					'format'=> 'data.getSongInfo',
				);
			break;

			case 'kugou':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'http://mobilecdn.kugou.com/api/v3/album/song',
					'body'	=> array(
						'albumid'	=> $id,
						'area_code'	=> 1,
						'plat'		=> 2,
						'page'		=> 1,
						'pagesize'	=> -1,
						'version'	=> 8990,
					),
					'format' => 'data.info',
				);
			break;

			case 'kuwo':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://www.kuwo.cn/album_detail/'.$id,
					'body'	=> array(),
					'format'=> 'album_kuwo',
				);
			break;
		}
		return $this->exec($api);
	}

	public function artist($id, $limit = 50)
	{
		switch ($this->requireSupportedPlatform()) {
			case 'netease':
				$api = array(
					'method'=> 'POST',
					'url'	=> 'https://music.163.com/api/v1/artist/'.$id,
					'body'	=> array(
						'ext'			=> 'true',
						'private_cloud'	=> 'true',
						'top'			=> $limit,
						'id'			=> $id,
					),
					'encode'=> 'netease_EAPI',
					'format'=> 'hotSongs',
				);
			break;

			case 'tencent':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://u.y.qq.com/cgi-bin/musicu.fcg',
					'body'	=> array(
						'format'	=> 'json',
						'data'		=> json_encode(array(
							'req_0'	=> array(
								'module'=> 'musichall.song_list_server',
								'method'=> 'GetSingerSongList',
								'param'	=> array('singerMid' => $id, 'begin' => 0, 'num' => (int) $limit, 'order' => 1),
							),
						)),
					),
					'format' => 'req_0.data.songList',
				);
			break;

			case 'kugou':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'http://mobilecdn.kugou.com/api/v3/singer/song',
					'body'	=> array(
						'singerid'	=> $id,
						'area_code'	=> 1,
						'page'		=> 1,
						'plat'		=> 0,
						'pagesize'	=> $limit,
						'version'	=> 8990,
					),
					'format'=> 'data.info',
				);
			break;

			case 'kuwo':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://www.kuwo.cn/api/www/artist/artistMusic',
					'body'	=> array(
						'artistid'		=> $id,
						'pn'			=> 1,
						'rn'			=> $limit,
						'httpsStatus'	=> 1,
					),
					'format' => 'data.list',
				);
			break;
		}

		return $this->exec($api);
	}

	public function playlist($id)
	{
		switch ($this->requireSupportedPlatform()) {
			case 'netease':
				$api = array(
					'method'=> 'POST',
					'url'	=> 'https://music.163.com/api/v6/playlist/detail',
					'body'	=> array(
						's'		=> '0',
						'id'		=> $id,
						'n'		=> '1000',
						't'		=> '0',
					),
					'encode'=> 'netease_EAPI',
					'format'=> 'playlist.tracks',
				);
			break;

			case 'tencent':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://c.y.qq.com/v8/fcg-bin/fcg_v8_playlist_cp.fcg',
					'body'	=> array(
						'id'		=> $id,
						'format'	=> 'json',
						'newsong'	=> 1,
						'platform'	=> 'jqspaframe.json',
					),
					'format'=> 'data.cdlist.0.songlist',
				);
			break;

			case 'kugou':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'http://mobilecdn.kugou.com/api/v3/special/song',
					'body'	=> array(
						'specialid'	=> $id,
						'area_code'	=> 1,
						'page'		=> 1,
						'plat'		=> 2,
						'pagesize'	=> -1,
						'version'	=> 8990,
					),
					'format'=> 'data.info',
				);
			break;

			case 'kuwo':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://www.kuwo.cn/api/www/playlist/playListInfo',
					'body'	=> array(
						'pid'			=> $id,
						'pn'			=> 1,
						'rn'			=> 1000,
						'httpsStatus'	=> 1,
					),
					'format' => 'data.musicList',
				);
			break;
		}

		return $this->exec($api);
	}

	public function url($id, $br = 320)
	{
		$clear = false;
		$this->temp['br'] = $br;
		switch ($this->requireSupportedPlatform()) {
			case 'netease':
				$api = array(
					'method'=> 'POST',
					'url'	=> 'https://music.163.com/api/song/enhance/player/url',
					'body'	=> array(
						'ids'	=> array($id),
						'br'	=> $br * 1000,
					),
					'encode'=> 'netease_EAPI',
					'decode'=> 'netease_url',
				);
			break;

			case 'tencent':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://c.y.qq.com/v8/fcg-bin/fcg_play_single_song.fcg',
					'body'	=> array(
						'songmid'	=> $id,
						'platform'	=> 'yqq',
						'format'	=> 'json',
					),
					'decode'=> 'tencent_url',
				);
			break;

			case 'kugou':
				$cookies = $this->kugou_cookies();
				if (!empty($cookies['t']) && !empty($cookies['KugooID'])) {
					$field = preg_match('/^[0-9a-f]{32}$/iD', $id) ? 'hash' : 'encode_album_audio_id';
					$api = $this->kugou_songinfo($field, $id, $cookies);
					$api['decode'] = $field === 'hash' ? 'kugou_signed_url' : 'kugou_songinfo_url';
					$result = $this->exec($api);
					if (!$this->format || $result !== null) {
						return $result;
					}
				}
				$api = array(
					'method'=> 'POST',
					'url'	=> 'http://media.store.kugou.com/v1/get_res_privilege',
					'body'	=> json_encode(array(
						'relate'	=> 1,
						'userid'	=> '0',
						'vip'		=> 0,
						'appid'		=> 1000,
						'token'		=> '',
						'behavior'	=> 'download',
						'area_code'	=> '1',
						'clientver'	=> '8990',
						'resource'	=> array(array(
							'id'	=> 0,
							'type'	=> 'audio',
							'hash'	=> $id,
						)),
					)),
					'decode'=> 'kugou_url',
				);
			break;

			case 'kuwo':
				$clear = true;
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://antiserver.kuwo.cn/anti.s',
					'body'	=> array(
						'format'	=> 'mp3',
						'rid'		=> $id,
						'response'	=> 'url',
						'type'		=> 'convert_url3',
					),
					'decode'=> 'kuwo_url',
				);
			break;
		}

		return $this->exec($api, $clear);
	}

	public function lyric($id)
	{
		switch ($this->requireSupportedPlatform()) {
			case 'netease':
				$api = array(
					'method'=> 'POST',
					'url'	=> 'https://music.163.com/api/song/lyric',
					'body'	=> array(
						'id'	=> $id,
						'os'	=> 'linux',
						'lv'	=> -1,
						'kv'	=> -1,
						'tv'	=> -1,
					),
					'encode'=> 'netease_EAPI',
					'decode'=> 'netease_lyric',
				);
			break;

			case 'tencent':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://c.y.qq.com/lyric/fcgi-bin/fcg_query_lyric_new.fcg',
					'body'	=> array(
						'songmid'	=> $id,
						'g_tk'		=> '5381',
					),
					'decode'=> 'tencent_lyric',
				);
			break;

			case 'kugou':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'http://krcs.kugou.com/search',
					'body'	=> array(
						'keyword'	=> '%20-%20',
						'ver'		=> 1,
						'hash'		=> $id,
						'client'	=> 'mobi',
						'man'		=> 'yes',
					),
					'decode'=> 'kugou_lyric',
				);
			break;

			case 'kuwo':
				$api = array(
					'method'=> 'GET',
					'url'	=> 'https://m.kuwo.cn/newh5/singles/songinfoandlrc',
					'body'	=> array(
						'musicId'		=> $id,
						'httpsStatus'	=> 1,
					),
					'decode'=> 'kuwo_lyric',
				);
			break;
		}

		return $this->exec($api);
	}

	public function pic($id, $size = 400)
	{
		$format = $this->format;
		try {
			$raw = $this->format(false)->song($id);
		} catch (\Exception $error) {
			$this->format = $format;
			throw $error;
		} catch (\Error $error) {
			$this->format = $format;
			throw $error;
		}
		$this->format = $format;
		$data = json_decode($raw, true);

		switch ($this->requireSupportedPlatform()) {
			case 'netease':
				// Older PHP callers pass a song ID; normalized results expose a cover ID.
				$url = !empty($data['songs'][0]['al']['picUrl']) ? $data['songs'][0]['al']['picUrl']
					: 'https://p3.music.126.net/'.$this->netease_encryptId((string) $id).'/'.$id.'.jpg';
				$url .= '?param='.$size.'y'.$size;
			break;

			case 'tencent':
				$albumId = !empty($data['data'][0]['album']['mid']) ? $data['data'][0]['album']['mid'] : $id;
				$size = (string) $size === '400' ? 500 : $size;
				$url = 'https://y.gtimg.cn/music/photo_new/T002R'.$size.'x'.$size.'M000'.rawurlencode($albumId).'.jpg?max_age=2592000';
			break;

			case 'kugou':
				$url = isset($data['imgUrl']) ? str_replace('{size}', $size, $data['imgUrl']) : '';
			break;

			case 'kuwo':
				if (isset($data['data'])) {
					$data = $data['data'];
				}
				if (isset($data[0])) {
					$data = $data[0];
				}
				if (!isset($data['id']) && !isset($data['rid'])) {
					$url = '';
				} elseif (!empty($data['pic']) || !empty($data['albumpic'])) {
					$url = !empty($data['pic']) ? $data['pic'] : $data['albumpic'];
				} elseif (empty($data['albumid']) || empty($data['album'])) {
					$url = 'https://img1.kuwo.cn/star/starheads/'.$size.'/s4s0/7/2832251303.jpg';
				} else {
					$api = array(
						'method'=> 'GET',
						'url'	=> 'https://mobilebasedata.kuwo.cn/basedata.s',
						'body'	=> array(
							'type'		=> 'get_album_info',
							'id'		=> $data['albumid'],
							'aapiver'	=> 1,
							'tmeapp'	=> 1,
							'spPrivilege'=> 0,
							'prod'		=> 'kwplayer_ip_11.1.0.0',
							'source'	=> 'kwplayer_ip_11.1.0.0_TJ.ipa',
							'corp'		=> 'kuwo',
							'plat'		=> 'ip',
							'newver'	=> 3,
							'province'	=> '',
							'city'		=> '',
							'notrace'	=> 0,
							'allpay'	=> 0,
						),
					);
					$album = json_decode($this->exec($api, true), true);
					$url = !empty($album['pic']) ? $album['pic'] : '';
				}
				$url = preg_replace('~/albumcover/[0-9]+/~', '/albumcover/'.(int) $size.'/', $url, 1);
			break;
		}

		return json_encode(array('url' => $url));
	}

	protected function curlset()
	{
		switch ($this->requireSupportedPlatform()) {
			case 'netease':
				$deviceId = strtoupper(bin2hex(openssl_random_pseudo_bytes(16)));
				$requestId = sprintf('%.0f_%04d', floor(microtime(true) * 1000), mt_rand(0, 999));
				return array(
					'Referer'			=> 'music.163.com',
					'Cookie'			=> 'osver=android; appver=8.7.01; os=android; deviceId='.$deviceId.'; channel=netease; requestId='.$requestId.'; __remember_me=true',
					'User-Agent'		=> 'Mozilla/5.0 (Linux; Android 11; M2007J3SC Build/RKQ1.200826.002; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/77.0.3865.120 MQQBrowser/6.2 TBS/045714 Mobile Safari/537.36 NeteaseMusic/8.7.01',
					'Accept'			=> '*/*',
					'Accept-Language'	=> 'zh-CN,zh;q=0.9,en-US;q=0.8,en;q=0.7',
					'Connection'		=> 'keep-alive',
					'Content-Type'		=> 'application/x-www-form-urlencoded',
				);

			case 'tencent':
				return array(
					'Referer'			=> 'http://y.qq.com',
					'Cookie'			=> 'pgv_pvi=22038528; pgv_si=s3156287488; pgv_pvid=5535248600; yplayer_open=1; ts_last=y.qq.com/portal/player.html; ts_uid=4847550686; yq_index=0; qqmusic_fromtag=66; player_exist=1',
					'User-Agent'		=> 'QQ%E9%9F%B3%E4%B9%90/54409 CFNetwork/901.1 Darwin/17.6.0 (x86_64)',
					'Accept'			=> '*/*',
					'Accept-Language'	=> 'zh-CN,zh;q=0.8,gl;q=0.6,zh-TW;q=0.4',
					'Connection'		=> 'keep-alive',
					'Content-Type'		=> 'application/x-www-form-urlencoded',
				);

			case 'kugou':
				return array(
					'User-Agent'		=> 'IPhone-8990-searchSong',
					'UNI-UserAgent'		=> 'iOS11.4-Phone8990-1009-0-WiFi',
				);

			case 'kuwo':
				return array(
					'Cookie'			=> 'Hm_lvt_cdb524f42f0ce19b169a8071123a4797=1623339177,1623339183; _ga=GA1.2.1195980605.1579367081; Hm_lpvt_cdb524f42f0ce19b169a8071123a4797=1623339982; kw_token=3E7JFQ7MRPL; _gid=GA1.2.747985028.1623339179; _gat=1',
					'csrf'				=> '3E7JFQ7MRPL',
					'Referer'			=> 'http://www.kuwo.cn/',
					'User-Agent'		=> 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/117.0.0.0 Safari/537.36 Edg/117.0.2045.47',
				);
		}
	}

	protected function netease_EAPI($api)
	{
		$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
		if (defined('JSON_UNESCAPED_LINE_TERMINATORS')) {
			$flags |= constant('JSON_UNESCAPED_LINE_TERMINATORS');
		}
		$body = json_encode($api['body'], $flags);
		$path = parse_url($api['url'], PHP_URL_PATH);
		$digest = md5('nobody'.$path.'use'.$body.'md5forencrypt');
		$message = $path.'-36cd479b6b5-'.$body.'-36cd479b6b5-'.$digest;
		$encrypted = openssl_encrypt($message, 'aes-128-ecb', 'e82ckenh8dichen8', OPENSSL_RAW_DATA);

		$api['url'] = str_replace('/api/', '/eapi/', $api['url']);
		$api['body'] = array('params' => strtoupper(bin2hex($encrypted)));

		return $api;
	}

	protected function netease_encryptId($id)
	{
		$magic = str_split('3go8&$8*3*3h0k(2)2');
		$song_id = str_split($id);
		for ($i = 0; $i < count($song_id); $i++) {
			$song_id[$i] = chr(ord($song_id[$i]) ^ ord($magic[$i % count($magic)]));
		}
		$result = base64_encode(md5(implode('', $song_id), 1));
		$result = str_replace(array('/', '+'), array('_', '-'), $result);

		return $result;
	}

	protected function netease_url($result)
	{
		$data = json_decode($result, true);
		if (isset($data['data'][0]['uf']['url'])) {
			$data['data'][0]['url'] = $data['data'][0]['uf']['url'];
		}
		if (isset($data['data'][0]['url'])) {
			$url = array(
				'url'	=> $data['data'][0]['url'],
				'size'	=> isset($data['data'][0]['size']) ? $data['data'][0]['size'] : 0,
				'br'	=> isset($data['data'][0]['br']) && is_numeric($data['data'][0]['br']) ? $data['data'][0]['br'] / 1000 : -1,
			);
		} else {
			$url = array(
				'url'	=> '',
				'size'	=> 0,
				'br'	=> -1,
			);
		}

		return json_encode($url);
	}

	protected function tencent_url($result)
	{
		$data = json_decode($result, true);
		$empty = array('url' => '', 'size' => 0, 'br' => -1);
		if (!isset($data['data'][0]['mid'], $data['data'][0]['file']['media_mid'], $data['data'][0]['type'])) {
			return json_encode($empty);
		}
		$guid = mt_rand() % 10000000000;

		$type = array(
			array('size_flac',	999,'F000',	'flac'),
			array('size_320mp3',320,'M800',	'mp3'),
			array('size_192aac',192,'C600',	'm4a'),
			array('size_128mp3',128,'M500',	'mp3'),
			array('size_96aac',	96,	'C400',	'm4a'),
			array('size_48aac',	48,	'C200',	'm4a'),
			array('size_24aac',	24,	'C100',	'm4a'),
		);

		$uin = '0';
		preg_match('/uin=(\d+)/', $this->header['Cookie'], $uin_match);
		if (count($uin_match)) {
			$uin = $uin_match[1];
		}

		$payload = array(
			'req_0'	=> array(
				'module'=> 'vkey.GetVkeyServer',
				'method'=> 'CgiGetVkey',
				'param'	=> array(
					'guid'		=> (string) $guid,
					'songmid'	=> array(),
					'filename'	=> array(),
					'songtype'	=> array(),
					'uin'		=> $uin,
					'loginflag'	=> 1,
					'platform'	=> '20',
				),
			),
		);

		foreach ($type as $vo) {
			$payload['req_0']['param']['songmid'][]	= $data['data'][0]['mid'];
			$payload['req_0']['param']['filename'][]= $vo[2].$data['data'][0]['file']['media_mid'].'.'.$vo[3];
			$payload['req_0']['param']['songtype'][]= $data['data'][0]['type'];
		}

		$api = array(
			'method'=> 'GET',
			'url'	=> 'https://u.y.qq.com/cgi-bin/musicu.fcg',
			'body'	=> array(
				'format'		=> 'json',
				'platform'		=> 'yqq.json',
				'needNewCode'	=> 0,
				'data'			=> json_encode($payload),
			),
		);
		$response = json_decode($this->exec($api), true);
		if (!isset($response['req_0']['data']['midurlinfo'], $response['req_0']['data']['sip'][0])) {
			return json_encode($empty);
		}
		$vkeys = $response['req_0']['data']['midurlinfo'];

		foreach ($type as $index => $vo) {
			if (!empty($data['data'][0]['file'][$vo[0]]) && $vo[1] <= $this->temp['br']) {
				if (!empty($vkeys[$index]['vkey']) && !empty($vkeys[$index]['purl'])) {
					$url = array(
						'url'	=> $response['req_0']['data']['sip'][0].$vkeys[$index]['purl'],
						'size'	=> $data['data'][0]['file'][$vo[0]],
						'br'	=> $vo[1],
					);
					break;
				}
			}
		}
		return json_encode(isset($url) ? $url : $empty);
	}

	protected function kugou_cookies()
	{
		$cookies = array();
		if (!empty($this->header['Cookie'])) {
			foreach (explode(';', $this->header['Cookie']) as $pair) {
				$parts = explode('=', $pair, 2);
				if (count($parts) === 2) {
					$cookies[trim($parts[0])] = trim($parts[1]);
				}
			}
		}
		return $cookies;
	}

	protected function kugou_songinfo($field, $id, $cookies)
	{
		$mid = !empty($cookies['mid']) ? $cookies['mid'] : (isset($cookies['kg_mid']) ? $cookies['kg_mid'] : '');
		$params = array(
			'srcappid'	=> '2919',
			'clientver'	=> '20000',
			'clienttime'=> sprintf('%.0f', floor(microtime(true) * 1000)),
			'mid'		=> $mid,
			'uuid'		=> !empty($cookies['uuid']) ? $cookies['uuid'] : $mid,
			'dfid'		=> !empty($cookies['dfid']) ? $cookies['dfid'] : (isset($cookies['kg_dfid']) ? $cookies['kg_dfid'] : ''),
			'appid'		=> '1014',
			'platid'	=> '4',
			$field		=> $id,
			'token'		=> $cookies['t'],
			'userid'	=> $cookies['KugooID'],
		);
		$pairs = array();
		foreach ($params as $key => $value) {
			$pairs[] = $key.'='.$value;
		}
		$pairs = explode('&', implode('&', $pairs));
		sort($pairs, SORT_STRING);
		$salt = 'NVPh5oo715z5DIWAeQlhMDsWXXQV4hwt';
		$params['signature'] = md5($salt.implode('', $pairs).$salt);
		return array('method' => 'GET', 'url' => 'https://wwwapi.kugou.com/play/songinfo', 'body' => $params);
	}

	protected function kugou_signed_url($result)
	{
		$data = json_decode($result, true);
		$track = $this->kugou_songinfo_track($data);
		if ($track['url'] === '' && !empty($data['data']['encode_album_audio_id'])) {
			$api = $this->kugou_songinfo('encode_album_audio_id', $data['data']['encode_album_audio_id'], $this->kugou_cookies());
			$track = $this->kugou_songinfo_track(json_decode($this->exec($api), true));
		}

		// Let url() try the legacy endpoint when the signed lookups yield no URL.
		return $track['url'] === '' ? null : json_encode($track);
	}

	protected function kugou_songinfo_url($result)
	{
		return json_encode($this->kugou_songinfo_track(json_decode($result, true)));
	}

	protected function kugou_songinfo_track($data)
	{
		$detail = isset($data['data']) ? $data['data'] : array();
		if (!isset($detail['bitrate']) || !is_numeric($detail['bitrate']) || $detail['bitrate'] <= 0 || $detail['bitrate'] > $this->temp['br']) {
			return array('url' => '', 'size' => 0, 'br' => -1);
		}
		$url = !empty($detail['play_url']) ? $detail['play_url'] : (!empty($detail['play_backup_url']) ? $detail['play_backup_url'] : '');
		return array(
			'url'	=> $url,
			'size'	=> $url && isset($detail['filesize']) ? $detail['filesize'] : 0,
			'br'	=> $url ? $detail['bitrate'] : -1,
		);
	}

	protected function kugou_url($result)
	{
		$data = json_decode($result, true);
		$max = 0;
		$url = array();
		$goods = isset($data['data'][0]['relate_goods']) && is_array($data['data'][0]['relate_goods'])
			? $data['data'][0]['relate_goods'] : array();
		foreach ($goods as $vo) {
			if (isset($vo['hash'], $vo['info']['bitrate']) && $vo['info']['bitrate'] <= $this->temp['br'] && $vo['info']['bitrate'] > $max) {
				$api = array(
					'method'=> 'GET',
					'url'	=> 'http://trackercdn.kugou.com/i/v2/',
					'body'	=> array(
						'hash'		=> $vo['hash'],
						'key'		=> md5($vo['hash'].'kgcloudv2'),
						'pid'		=> 3,
						'behavior'	=> 'play',
						'cmd'		=> '25',
						'version'	=> 8990,
					),
				);
				$t = json_decode($this->exec($api), true);
				if (!empty($t['url']) && isset($t['bitRate'], $t['fileSize']) && is_numeric($t['bitRate'])) {
					$bitrate = $t['bitRate'] / 1000;
					if ($bitrate <= $max || $bitrate > $this->temp['br']) {
						continue;
					}
					$max = $bitrate;
					$url = array(
						'url'	=> is_array($t['url']) ? reset($t['url']) : $t['url'],
						'size'	=> $t['fileSize'],
						'br'	=> $bitrate,
					);
				}
			}
		}
		if (!isset($url['url'])) {
			$url = array(
				'url'	=> '',
				'size'	=> 0,
				'br'	=> -1,
			);
		}

		return json_encode($url);
	}

	protected function kuwo_url($result)
	{
		$data = json_decode($result, true);
		$url = '';
		if (isset($data['code']) && $data['code'] == 200) {
			if (!empty($data['data']['url'])) {
				$url = $data['data']['url'];
			} elseif (!empty($data['url'])) {
				$url = $data['url'];
			}
		} elseif (is_string($result) && preg_match('~^https?://\S+$~iD', trim($result))) {
			$url = trim($result);
		}
		return json_encode(array('url' => $url, 'br' => $url === '' ? -1 : 128));
	}

	protected function netease_lyric($result)
	{
		$result = json_decode($result, true);
		$data = array(
			'lyric'	=> isset($result['lrc']['lyric']) ? $result['lrc']['lyric'] : '',
			'tlyric'=> isset($result['tlyric']['lyric']) ? $result['tlyric']['lyric'] : '',
		);

		return json_encode($data, JSON_UNESCAPED_UNICODE);
	}

	protected function tencent_lyric($result)
	{
		$result = trim($result);
		if (strpos($result, 'MusicJsonCallback(') === 0) {
			$result = substr(rtrim($result, ";)\r\n "), 18);
		}
		$result = json_decode($result, true);
		$data = array(
			'lyric'	=> isset($result['lyric']) ? $this->tencent_lyric_text($result['lyric']) : '',
			'tlyric'=> isset($result['trans']) ? $this->tencent_lyric_text($result['trans']) : '',
		);

		return json_encode($data, JSON_UNESCAPED_UNICODE);
	}

	protected function tencent_lyric_text($text)
	{
		return str_replace("\xC2\xA0", ' ', html_entity_decode(base64_decode($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}

	protected function kugou_lyric($result)
	{
		$result = json_decode($result, true);
		if (!isset($result['candidates'][0]['accesskey'], $result['candidates'][0]['id'])) {
			return json_encode(array('lyric' => '', 'tlyric' => ''));
		}
		$api = array(
			'method'=> 'GET',
			'url'	=> 'http://lyrics.kugou.com/download',
			'body'	=> array(
				'charset'	=> 'utf8',
				'accesskey'	=> $result['candidates'][0]['accesskey'],
				'id'		=> $result['candidates'][0]['id'],
				'client'	=> 'mobi',
				'fmt'		=> 'lrc',
				'ver'		=> 1,
			),
		);
		$data = json_decode($this->exec($api), true);
		$arr = array(
			'lyric'	=> isset($data['content']) ? base64_decode($data['content']) : '',
			'tlyric'=> '',
		);

		return json_encode($arr, JSON_UNESCAPED_UNICODE);
	}

	protected function kuwo_lyric($result)
	{
		$data = json_decode($result, true);
		$lyric = '';
		if (isset($data['data']['lrclist']) && is_array($data['data']['lrclist'])) {
			foreach ($data['data']['lrclist'] as $line) {
				if (!isset($line['time'], $line['lineLyric']) || !is_numeric($line['time'])) {
					continue;
				}
				$centiseconds = (int) round($line['time'] * 100);
				$lyric .= sprintf(
					"[%02d:%02d.%02d]%s\n",
					floor($centiseconds / 6000),
					floor($centiseconds / 100) % 60,
					$centiseconds % 100,
					$line['lineLyric']
				);
			}
		}
		return json_encode(array('lyric' => $lyric, 'tlyric' => ''), JSON_UNESCAPED_UNICODE);
	}

	protected function format_netease($data)
	{
		if (!isset($data['id'])) {
			return array();
		}
		$result = array(
			'id'		=> $data['id'],
			'name'		=> isset($data['name']) ? $data['name'] : '',
			'artist'	=> array(),
			'album'		=> isset($data['al']['name']) ? $data['al']['name'] : '',
			'pic_id'	=> isset($data['al']['pic_str']) ? $data['al']['pic_str'] : (isset($data['al']['pic']) ? $data['al']['pic'] : ''),
			'url_id'	=> $data['id'],
			'lyric_id'	=> $data['id'],
			'source'	=> 'netease',
		);
		if (isset($data['al']['picUrl']) && preg_match('/\/(\d+)\./', $data['al']['picUrl'], $match)) {
			$result['pic_id'] = $match[1];
		}
		if (isset($data['ar']) && is_array($data['ar'])) {
			foreach ($data['ar'] as $artist) {
				if (isset($artist['name'])) {
					$result['artist'][] = $artist['name'];
				}
			}
		}

		return $result;
	}

	protected function format_tencent($data)
	{
		if (isset($data['musicData'])) {
			$data = $data['musicData'];
		} elseif (isset($data['songInfo'])) {
			$data = $data['songInfo'];
		}
		$id = !empty($data['songmid']) ? $data['songmid'] : (isset($data['mid']) ? $data['mid'] : '');
		$album = isset($data['album']['title']) ? $data['album']['title'] : (isset($data['albumname']) ? $data['albumname'] : '');
		$result = array(
			'id'		=> $id,
			'name'		=> !empty($data['songname']) ? $data['songname'] : (isset($data['name']) ? $data['name'] : ''),
			'artist'	=> array(),
			'album'		=> trim($album),
			'pic_id'	=> !empty($data['album']['mid']) ? $data['album']['mid'] : (isset($data['albummid']) ? $data['albummid'] : ''),
			'url_id'	=> $id,
			'lyric_id'	=> $id,
			'source'	=> 'tencent',
		);
		if (isset($data['singer']) && is_array($data['singer'])) {
			foreach ($data['singer'] as $singer) {
				if (isset($singer['name'])) {
					$result['artist'][] = $singer['name'];
				}
			}
		}

		return $result;
	}

	protected function format_kugou($data)
	{
		$hash = isset($data['hash']) ? $data['hash'] : '';
		$filename = !empty($data['filename']) ? $data['filename'] : (isset($data['fileName']) ? $data['fileName'] : '');
		$name = $filename;
		$artists = array();
		if (isset($data['authors']) && is_array($data['authors'])) {
			foreach ($data['authors'] as $author) {
				if (isset($author['author_name'])) {
					$artists[] = $author['author_name'];
				}
			}
		}
		if (strpos($filename, ' - ') !== false) {
			list($artist, $name) = explode(' - ', $filename, 2);
			if (!$artists) {
				$artists = explode('、', $artist);
			}
		}

		return array(
			'id'		=> $hash,
			'name'		=> !empty($data['songName']) ? $data['songName'] : $name,
			'artist'	=> $artists,
			'album'		=> isset($data['album_name']) ? $data['album_name'] : '',
			'url_id'	=> $hash,
			'pic_id'	=> $hash,
			'lyric_id'	=> $hash,
			'source'	=> 'kugou',
		);
	}

	protected function format_kuwo($data)
	{
		if (isset($data['MUSICRID'])) {
			$id = preg_replace('/^MUSIC_/', '', $data['MUSICRID']);
			$name = isset($data['NAME']) ? $data['NAME'] : '';
			$artist = isset($data['ARTIST']) ? $data['ARTIST'] : '';
			$album = isset($data['ALBUM']) ? $data['ALBUM'] : '';
		} elseif (isset($data['rid']) || isset($data['id'])) {
			$id = isset($data['rid']) ? $data['rid'] : $data['id'];
			$name = isset($data['name']) ? $data['name'] : '';
			$artist = isset($data['artist']) ? $data['artist'] : '';
			$album = isset($data['album']) ? $data['album'] : '';
		} else {
			return array();
		}
		return array(
			'id'		=> $id,
			'name'		=> $name,
			'artist'	=> $artist === '' ? array() : explode('&', $artist),
			'album'		=> $album,
			'pic_id'	=> $id,
			'url_id'	=> $id,
			'lyric_id'	=> $id,
			'source'	=> 'kuwo',
		);
	}

	protected function format_song_kuwo($data)
	{
		return $this->format_kuwo($data);
	}

	protected function format_album_kuwo($data)
	{
		$songs = array();
		if (!is_string($data) || trim($data) === '') {
			return $songs;
		}
		$dom = new DOMDocument();
		$dom->loadHTML('<?xml encoding="UTF-8">'.$data, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		$xpath = new DOMXPath($dom);
		$rows = $xpath->query("//ul[contains(concat(' ', normalize-space(@class), ' '), ' album_list ')]//li");
		foreach ($rows as $row) {
			$link = $xpath->query(".//div[contains(concat(' ', normalize-space(@class), ' '), ' song_name ')]//a[@href]", $row)->item(0);
			if (!($link instanceof DOMElement) || !preg_match('~/play_detail/(\d+)(?:[/?#]|$)~', $link->getAttribute('href'), $matches)) {
				continue;
			}
			$artist = $xpath->query(".//div[contains(concat(' ', normalize-space(@class), ' '), ' song_artist ')]//span", $row)->item(0);
			$album = $xpath->query(".//div[contains(concat(' ', normalize-space(@class), ' '), ' song_album ')]//span", $row)->item(0);
			$songs[] = $this->format_kuwo(array(
				'id'	=> $matches[1],
				'name'	=> $link->hasAttribute('title') ? $link->getAttribute('title') : trim($link->textContent),
				'artist'=> $artist instanceof DOMElement ? ($artist->hasAttribute('title') ? $artist->getAttribute('title') : trim($artist->textContent)) : '',
				'album'	=> $album instanceof DOMElement ? ($album->hasAttribute('title') ? $album->getAttribute('title') : trim($album->textContent)) : '',
			));
		}
		return $songs;
	}
}

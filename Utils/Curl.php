<?php

namespace GameHub\Utils;

use RuntimeException;
use CurlHandle;

/**
 * CURL 请求封装类
 * 
 * 提供简洁的 HTTP 请求方法，支持 GET/POST/PUT/DELETE 等常用请求方式
 */
class Curl
{
    /**
     * @var CurlHandle cURL 句柄
     */
    private CurlHandle $ch;

    /**
     * @var array 默认的 CURL 选项
     */
    private $defaultOptions = [
        CURLOPT_RETURNTRANSFER => true,    // 返回结果而不直接输出
        CURLOPT_FOLLOWLOCATION => true,    // 跟随重定向
        CURLOPT_AUTOREFERER    => true,   // 自动设置 Referer
        CURLOPT_CONNECTTIMEOUT  => 30,     // 连接超时时间(秒)
        CURLOPT_TIMEOUT         => 60,     // 执行超时时间(秒)
        CURLOPT_SSL_VERIFYPEER => false,  // 不验证SSL证书
        CURLOPT_SSL_VERIFYHOST => false,   // 不验证SSL主机
        CURLOPT_USERAGENT       => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 11_6_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/112.0.0.0 Safari/537.36 Edg/111.0.2754.49', // 默认 User-Agent
    ];

    /**
     * @var array 当前请求头
     */
    private $headers = [];

    /**
     * 构造函数
     */
    public function __construct()
    {
        $this->init();
    }

    /**
     * 初始化 CURL
     * 
     * @return void
     * @throws RuntimeException 当初始化失败时抛出异常
     */
    private function init(): void
    {
        $ch = curl_init();
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL');
        }
        $this->ch = $ch;
        curl_setopt_array($this->ch, $this->defaultOptions);
    }

    /**
     * 设置 CURL 选项
     * 
     * @param int $option CURLOPT_XXX 选项
     * @param mixed $value 选项值
     * @return $this
     */
    public function setOption($option, $value)
    {
        curl_setopt($this->ch, $option, $value);
        return $this;
    }

    /**
     * 批量设置 CURL 选项
     * 
     * @param array $options 选项数组 [CURLOPT_XXX => value]
     * @return $this
     */
    public function setOptions(array $options)
    {
        curl_setopt_array($this->ch, $options);
        return $this;
    }

    /**
     * 设置请求头
     * 
     * @param array $headers 头信息数组 ['Content-Type: application/json']
     * @return $this
     */
    public function setHeaders(array $headers)
    {
        $this->headers = array_merge($this->headers, $headers);
        $this->setOption(CURLOPT_HTTPHEADER, $this->headers);
        return $this;
    }

    /**
     * 清除所有请求头
     * 
     * @return $this
     */
    public function clearHeaders()
    {
        $this->headers = [];
        $this->setOption(CURLOPT_HTTPHEADER, []);
        return $this;
    }

    /**
     * 设置超时时间
     * 
     * @param int $timeout 超时时间(秒)
     * @return $this
     */
    public function setTimeout($timeout)
    {
        $this->setOption(CURLOPT_TIMEOUT, $timeout);
        return $this;
    }

    /**
     * 设置连接超时时间
     * 
     * @param int $timeout 连接超时时间(秒)
     * @return $this
     */
    public function setConnectTimeout($timeout)
    {
        $this->setOption(CURLOPT_CONNECTTIMEOUT, $timeout);
        return $this;
    }

    /**
     * 设置 Referer
     * 
     * @param string $referer
     * @return $this
     */
    public function setReferer($referer)
    {
        $this->setOption(CURLOPT_REFERER, $referer);
        return $this;
    }

    /**
     * 设置 User-Agent
     * 
     * @param string $userAgent
     * @return $this
     */
    public function setUserAgent($userAgent)
    {
        $this->setOption(CURLOPT_USERAGENT, $userAgent);
        return $this;
    }

    /**
     * 设置 Cookie
     * 
     * @param string $cookie Cookie字符串或文件路径
     * @param bool $isFile 是否是文件路径
     * @return $this
     */
    public function setCookie($cookie, $isFile = false)
    {
        if ($isFile) {
            $this->setOption(CURLOPT_COOKIEFILE, $cookie);
        } else {
            $this->setOption(CURLOPT_COOKIE, $cookie);
        }
        return $this;
    }

    /**
     * 设置代理
     * 
     * @param string $proxy 代理地址
     * @param int $port 代理端口
     * @param string $type 代理类型 (HTTP/SOCKS4/SOCKS5)
     * @param string $auth 代理认证 (username:password)
     * @return $this
     */
    public function setProxy($proxy, $port = 1080, $type = 'HTTP', $auth = '')
    {
        $this->setOption(CURLOPT_PROXY, $proxy);
        $this->setOption(CURLOPT_PROXYPORT, $port);

        $proxyType = CURLPROXY_HTTP;
        if (strtoupper($type) === 'SOCKS4') {
            $proxyType = CURLPROXY_SOCKS4;
        } elseif (strtoupper($type) === 'SOCKS5') {
            $proxyType = CURLPROXY_SOCKS5;
        }
        $this->setOption(CURLOPT_PROXYTYPE, $proxyType);

        if (!empty($auth)) {
            $this->setOption(CURLOPT_PROXYUSERPWD, $auth);
        }

        return $this;
    }

    /**
     * 执行 GET 请求
     * 
     * @param string $url 请求地址
     * @param array $params 请求参数
     * @return array [code, body, info]
     */
    public function get($url, array $params = [])
    {
        if (!empty($params)) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
        }

        $this->setOption(CURLOPT_URL, $url);
        $this->setOption(CURLOPT_HTTPGET, true);
        $this->setOption(CURLOPT_CUSTOMREQUEST, 'GET');
        $this->setOption(CURLOPT_POST, false);
        $this->setOption(CURLOPT_POSTFIELDS, null);

        return $this->execute();
    }

    /**
     * 执行 POST 请求
     * 
     * @param string $url 请求地址
     * @param array|string $data 请求数据
     * @param bool $isJson 是否发送 JSON 数据
     * @return array [code, body, info]
     */
    public function post($url, $data = [], $isJson = false)
    {
        $this->setOption(CURLOPT_URL, $url);
        $this->setOption(CURLOPT_POST, true);
        $this->setOption(CURLOPT_CUSTOMREQUEST, 'POST');

        // 清除之前的 Content-Type 头
        $this->headers = array_filter($this->headers, function ($header) {
            return stripos($header, 'Content-Type:') === false;
        });

        if ($isJson) {
            $this->setHeaders(['Content-Type: application/json']);
            $postData = is_array($data) ? json_encode($data) : $data;
        } else {
            // 对于表单数据，使用 multipart/form-data 而不是 application/x-www-form-urlencoded
            $this->setHeaders(['Content-Type: multipart/form-data']);
            $postData = $data; // 直接传递数组，让 cURL 自动处理
        }

        $this->setOption(CURLOPT_POSTFIELDS, $postData);

        return $this->execute();
    }

    /**
     * 执行 POST 请求（表单格式）
     * 
     * @param string $url 请求地址
     * @param array $data 表单数据
     * @return array [code, body, info]
     */
    public function postForm($url, array $data = [])
    {
        $this->setOption(CURLOPT_URL, $url);
        $this->setOption(CURLOPT_POST, true);
        $this->setOption(CURLOPT_CUSTOMREQUEST, 'POST');

        // 清除之前的 Content-Type 头
        $this->headers = array_filter($this->headers, function ($header) {
            return stripos($header, 'Content-Type:') === false;
        });

        $this->setHeaders(['Content-Type: application/x-www-form-urlencoded']);
        $this->setOption(CURLOPT_POSTFIELDS, http_build_query($data));

        return $this->execute();
    }

    /**
     * 执行 PUT 请求
     * 
     * @param string $url 请求地址
     * @param array|string $data 请求数据
     * @param bool $isJson 是否发送 JSON 数据
     * @return array [code, body, info]
     */
    public function put($url, $data = [], $isJson = false)
    {
        $this->setOption(CURLOPT_URL, $url);
        $this->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');

        // 清除之前的 Content-Type 头
        $this->headers = array_filter($this->headers, function ($header) {
            return stripos($header, 'Content-Type:') === false;
        });

        if ($isJson) {
            $this->setHeaders(['Content-Type: application/json']);
            $this->setOption(CURLOPT_POSTFIELDS, is_array($data) ? json_encode($data) : $data);
        } else {
            $this->setHeaders(['Content-Type: multipart/form-data']);
            $this->setOption(CURLOPT_POSTFIELDS, $data);
        }

        return $this->execute();
    }

    /**
     * 执行 DELETE 请求
     * 
     * @param string $url 请求地址
     * @param array|string $data 请求数据
     * @return array [code, body, info]
     */
    public function delete($url, $data = [])
    {
        $this->setOption(CURLOPT_URL, $url);
        $this->setOption(CURLOPT_CUSTOMREQUEST, 'DELETE');

        if (!empty($data)) {
            // 清除之前的 Content-Type 头
            $this->headers = array_filter($this->headers, function ($header) {
                return stripos($header, 'Content-Type:') === false;
            });

            if (is_array($data)) {
                $this->setHeaders(['Content-Type: multipart/form-data']);
            }
            $this->setOption(CURLOPT_POSTFIELDS, $data);
        } else {
            $this->setOption(CURLOPT_POSTFIELDS, null);
        }

        return $this->execute();
    }

    /**
     * 执行请求并返回结果
     * 
     * @return array [code, body, info]
     * @throws RuntimeException 当请求失败时抛出异常
     */
    private function execute()
    {
        // 确保头信息是最新的
        $this->setOption(CURLOPT_HTTPHEADER, $this->headers);

        $response = curl_exec($this->ch);
        $info = curl_getinfo($this->ch);
        $error = curl_error($this->ch);
        $errno = curl_errno($this->ch);

        if ($errno) {
            throw new RuntimeException(sprintf('Curl error: %s (code: %d)', $error, $errno));
        }

        return [
            'code' => $info['http_code'],
            'body' => $response,
            'info' => $info
        ];
    }

    /**
     * 获取最后一次请求的信息
     * 
     * @return array|null
     */
    public function getLastInfo()
    {
        return curl_getinfo($this->ch);
    }

    /**
     * 获取最后一次请求的错误信息
     * 
     * @return string
     */
    public function getLastError()
    {
        return curl_error($this->ch);
    }

    /**
     * 获取最后一次请求的错误码
     * 
     * @return int
     */
    public function getLastErrno()
    {
        return curl_errno($this->ch);
    }

    /**
     * 重置 CURL 选项
     * 
     * @return $this
     */
    public function reset()
    {
        curl_reset($this->ch);
        $this->setOptions($this->defaultOptions);
        $this->headers = [];
        return $this;
    }

    /**
     * 关闭 CURL 资源
     */
    public function close(): void
    {
        if (isset($this->ch) && $this->ch instanceof \CurlHandle) {
            unset($this->ch);
        }
    }

    /**
     * 析构函数
     */
    public function __destruct()
    {
        if (isset($this->ch)) {
            $this->close();
        }
    }
}

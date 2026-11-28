<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class Pay extends BaseModel
{

    use SoftDeletes;

    protected $table = 'pays';

    protected $casts = [
        'merchant_id' => \App\Casts\EncryptedOrPlaintext::class,
        'merchant_key' => \App\Casts\EncryptedOrPlaintext::class,
        'merchant_pem' => \App\Casts\EncryptedOrPlaintext::class,
    ];

    /**
     * 跳转
     */
    const METHOD_JUMP = 1;

    /**
     * 扫码
     */
    const METHOD_SCAN = 2;

    /**
     * 电脑
     */
    const PAY_CLIENT_PC = 1;

    /**
     * 手机
     */
    const PAY_CLIENT_MOBILE = 2;

    /**
     * 通用
     */
    const PAY_CLIENT_ALL = 3;

    /**
     * 易支付渠道标识
     */
    const YIPAY_HANDLEROUTE = '/pay/yipay';

    /**
     * 出厂占位凭据。install.sql 里的这些值不是真实密钥。
     */
    const PLACEHOLDER_MERCHANT_ID = '商户号';
    const PLACEHOLDER_MERCHANT_PEM = '密钥';

    /**
     * 各支付渠道真正需要的凭据字段。
     *
     * required: 必须非空且不能是出厂占位值的字段。
     * urls:     必须是 http(s) 绝对地址的字段。
     */
    private const GATEWAY_CREDENTIAL_RULES = [
        'pay/yipay' => [
            'required' => ['merchant_id', 'merchant_key', 'merchant_pem'],
            'urls' => ['merchant_key'],
        ],
        'pay/mapay' => [
            'required' => ['merchant_id', 'merchant_key', 'merchant_pem'],
            'urls' => ['merchant_key'],
        ],
        'pay/vpay' => [
            'required' => ['merchant_id', 'merchant_pem'],
            'urls' => ['merchant_pem'],
        ],
        'pay/payjs' => [
            'required' => ['merchant_id', 'merchant_pem'],
            'urls' => [],
        ],
        'pay/paysapi' => [
            'required' => ['merchant_id', 'merchant_pem'],
            'urls' => [],
        ],
        'pay/epusdt' => [
            'required' => ['merchant_id', 'merchant_pem'],
            'urls' => ['merchant_pem'],
        ],
        'pay/tokenpay' => [
            'required' => ['merchant_id', 'merchant_key', 'merchant_pem'],
            'urls' => ['merchant_pem'],
        ],
        'pay/coinbase' => [
            'required' => ['merchant_key', 'merchant_pem'],
            'urls' => [],
        ],
        'pay/stripe' => [
            'required' => ['merchant_id', 'merchant_pem'],
            'urls' => [],
        ],
    ];

    /**
     * 已启用的渠道必须配置可用凭据，禁止把出厂样例值带入生产。
     */
    protected static function booted(): void
    {
        static::saving(function (Pay $pay) {
            if ((int) $pay->is_open !== self::STATUS_OPEN) {
                return;
            }

            if (!$pay->hasUsableCredentials()) {
                throw ValidationException::withMessages([
                    'is_open' => __('dujiaoka.prompt.abnormal_payment_channel'),
                ]);
            }
        });
    }

    /**
     * 归一化支付渠道路由（忽略首尾斜杠）。
     *
     * @return string
     */
    public function normalizedHandleroute(): string
    {
        return trim((string) $this->pay_handleroute, "/ \t\n\r\0\x0B");
    }

    /**
     * 是否为易支付渠道。
     *
     * @return bool
     */
    public function isYipayGateway(): bool
    {
        return $this->normalizedHandleroute() === trim(self::YIPAY_HANDLEROUTE, '/');
    }

    /**
     * 易支付凭据是否可用（非空、非出厂占位符、网关地址为 http(s) URL）。
     *
     * 只有返回 true 的易支付渠道才允许发起支付或接受异步通知，避免
     * install.sql 里的公开占位符被当作签名密钥使用（见审计 PQ-01）。
     *
     * 使用模型访问器读取，因此 EncryptedOrPlaintext 加密仍正常工作。
     *
     * @return bool
     */
    public function hasUsableYipayCredentials(): bool
    {
        return $this->isYipayGateway() && $this->hasUsableCredentials();
    }

    /**
     * 当前渠道是否配置了可用凭据。
     *
     * 任何空字段、出厂占位值或非 http(s) 的网关地址都视为不可用。
     * 未知的 pay_handleroute 也直接拒绝，避免拼写错误绕过校验。
     *
     * @return bool
     */
    public function hasUsableCredentials(): bool
    {
        $rules = self::GATEWAY_CREDENTIAL_RULES[$this->normalizedHandleroute()] ?? null;
        if ($rules === null) {
            return false;
        }

        foreach ($rules['required'] as $field) {
            $value = trim((string) $this->getAttribute($field));
            if ($value === '' || self::isFactoryPlaceholder($value)) {
                return false;
            }
        }

        foreach ($rules['urls'] as $field) {
            if (!self::isHttpUrl((string) $this->getAttribute($field))) {
                return false;
            }
        }

        return true;
    }

    /**
     * 是否为 install.sql 中的出厂样例值。
     *
     * @param string $value
     * @return bool
     */
    private static function isFactoryPlaceholder(string $value): bool
    {
        return in_array(trim($value), [
            self::PLACEHOLDER_MERCHANT_ID,
            self::PLACEHOLDER_MERCHANT_PEM,
            '支付宝公钥',
            '商户私钥',
            'V 免签通讯密钥',
            'V 免签地址 例如 https://vpay.qq.com/    结尾必须有/',
            'API密钥',
            '共享密钥',
            '你的API密钥',
            'api请求地址',
            'https://token-pay.xxx.com',
            'pk开头的可发布密钥',
            'sk开头的密钥',
            '不填即可',
            '费率',
        ], true);
    }

    /**
     * 校验字符串是否为 http(s) 绝对地址。
     *
     * @param string $url
     * @return bool
     */
    public static function isHttpUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
    }

    public static function getMethodMap()
    {
        return [
            self::METHOD_JUMP => admin_trans('pay.fields.method_jump'),
            self::METHOD_SCAN => admin_trans('pay.fields.method_scan'),
        ];
    }

    public static function getClientMap()
    {
        return [
            self::PAY_CLIENT_PC => admin_trans('pay.fields.pay_client_pc'),
            self::PAY_CLIENT_MOBILE => admin_trans('pay.fields.pay_client_mobile'),
            self::PAY_CLIENT_ALL => admin_trans('pay.fields.pay_client_all'),
        ];
    }

}

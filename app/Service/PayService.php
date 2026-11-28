<?php
/**
 * The file was created by Assimon.
 *
 * @author    assimon<ashang@utf8.hk>
 * @copyright assimon<ashang@utf8.hk>
 * @link      http://utf8.hk/
 */

namespace App\Service;


use App\Models\Pay;

class PayService
{

    /**
     * 加载支付网关
     *
     * 没有可用渠道时返回空数组而不是 null：buy 视图会直接 @foreach($payways)，
     * foreach(null) 在 PHP 8 是 E_WARNING，会被框架转成 500。
     *
     * @param string|int $payClient 支付场景客户端
     * @return array
     *
     * @author    assimon<ashang@utf8.hk>
     * @copyright assimon<ashang@utf8.hk>
     * @link      http://utf8.hk/
     */
    public function pays(string $payClient = Pay::PAY_CLIENT_PC): array
    {
        $payGateway = Pay::query()
            ->whereIn('pay_client', [$payClient, Pay::PAY_CLIENT_ALL])
            ->where('is_open', Pay::STATUS_OPEN)
            ->get();

        // 已启用但仍是空/出厂样例凭据的渠道不能出现在前台。
        return $payGateway
            ->filter(fn (Pay $pay) => $pay->hasUsableCredentials())
            ->values()
            ->toArray();
    }

    /**
     * 通过支付标识获得支付配置
     *
     * @param string $check 支付标识
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Model|object|null
     *
     * @author    assimon<ashang@utf8.hk>
     * @copyright assimon<ashang@utf8.hk>
     * @link      http://utf8.hk/
     */
    public function detailByCheck(string $check)
    {
        $gateway = Pay::query()
            ->where('pay_check', $check)
            ->where('is_open', Pay::STATUS_OPEN)
            ->first();

        return $gateway && $gateway->hasUsableCredentials() ? $gateway : null;
    }

    /**
     * 通过id查询支付网关
     *
     * @param int $id 支付网关id
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Model|object|null
     *
     * @author    assimon<ashang@utf8.hk>
     * @copyright assimon<ashang@utf8.hk>
     * @link      http://utf8.hk/
     */
    public function detail(int $id)
    {
        $gateway = Pay::query()
            ->where('id', $id)
            ->where('is_open', Pay::STATUS_OPEN)
            ->first();

        return $gateway && $gateway->hasUsableCredentials() ? $gateway : null;
    }

}

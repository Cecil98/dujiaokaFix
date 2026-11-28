<?php
namespace App\Http\Controllers\Pay;

use App\Exceptions\RuleValidationException;
use App\Http\Controllers\PayController;
use Illuminate\Http\Request;

class YipayController extends PayController
{

    public function gateway(string $payway, string $orderSN)
    {
        try {
            // 加载网关
            $this->loadGateWay($orderSN, $payway, '/pay/yipay');
            // 拒绝未配置或仍使用出厂占位符密钥的渠道（PQ-01）
            if (!$this->payGateway->hasUsableYipayCredentials()) {
                throw new RuleValidationException(__('dujiaoka.prompt.abnormal_payment_channel'));
            }
            //组装支付参数
            $parameter = [
                'pid' =>  $this->payGateway->merchant_id,
                'type' => $payway,
                'out_trade_no' => $this->order->order_sn,
                'return_url' => route('yipay-return', ['order_id' => $this->order->order_sn]),
                'notify_url' => url($this->payGateway->pay_handleroute . '/notify_url'),
                'name'   => $this->order->order_sn,
                'money'  => (float)$this->order->actual_price,
                'sign' => $this->payGateway->merchant_pem,
                'sign_type' =>'MD5'
            ];
            ksort($parameter); //重新排序$data数组
            reset($parameter); //内部指针指向数组中的第一个元素
            $sign = '';
            foreach ($parameter as $key => $val) {
                if ($key === "sign" || $key === "sign_type" || $val === "") continue;
                if ($key !== 'sign') {
                    if ($sign !== '') {
                        $sign .= "&";
                    }
                    $sign .= "$key=$val"; //拼接为url参数形式
                }
            }

            $sign = md5($sign . $this->payGateway->merchant_pem);//密码追加进入开始MD5签名
            $parameter['sign'] = $sign;
            //待请求参数数组
            $sHtml = "<form id='alipaysubmit' name='alipaysubmit' action='" . e((string) $this->payGateway->merchant_key) . "' method='get'>";

            foreach($parameter as $key => $val) {
                $sHtml.= "<input type='hidden' name='".e((string) $key)."' value='".e((string) $val)."'/>";
            }

            //submit按钮控件请不要含有name属性
            $sHtml = $sHtml."<input type='submit' value=''></form>";
            $sHtml = $sHtml."<script>document.forms['alipaysubmit'].submit();</script>";
            return $sHtml;
        } catch (RuleValidationException $exception) {
            return $this->err($exception->getMessage());
        }
    }

    public function notifyUrl(Request $request)
    {
        $data = $request->all();
        if (!$this->hasRequiredFields($data, ['out_trade_no', 'trade_no', 'money', 'sign'])) {
            return 'fail';
        }
        $order = $this->orderService->detailOrderSN($data['out_trade_no']);
        if (!$order) {
            return 'fail';
        }
        $payGateway = $this->payService->detail($order->pay_id);
        if (!$payGateway) {
            return 'fail';
        }
        if (!$this->isExpectedGatewayRoute($payGateway->pay_handleroute, '/pay/yipay')) {
            return 'fail';
        }
        // 未配置或仍使用出厂占位符密钥的渠道直接拒绝回调（PQ-01）
        if (!$payGateway->hasUsableYipayCredentials()) {
            return 'fail';
        }
        // 回调必须明确携带成功状态；不能因为缺省 trade_status 就跳过校验。
        // 兼容常见易支付实现的 trade_status 与 status 两种字段。
        $tradeStatus = $data['trade_status'] ?? null;
        if ($tradeStatus === null || $tradeStatus === '') {
            $tradeStatus = $data['status'] ?? null;
        }
        if (!is_scalar($tradeStatus) || !in_array((string) $tradeStatus, ['TRADE_SUCCESS', 'TRADE_FINISHED', '1', 'success'], true)) {
            return 'fail';
        }
        ksort($data); //重新排序$data数组
        reset($data); //内部指针指向数组中的第一个元素
        $sign = '';
        foreach ($data as $key => $val) {
            if ($key === "sign" || $key === "sign_type" || $val === "") continue;
            if ($key !== 'sign') {
                if ($sign !== '') {
                    $sign .= "&";
                }
                $sign .= "$key=$val"; //拼接为url参数形式
            }
        }
        $expectedSign = md5($sign . $payGateway->merchant_pem);
        if (!$this->secureCompare($expectedSign, $data['sign'])) { //不合法的数据
            return 'fail';  //返回失败 继续补单
        } else {
            //合法的数据
            //业务处理；金额不一致/重复交易号等业务异常对网关返回 fail，避免 500
            try {
                $this->orderProcessService->completedOrder($data['out_trade_no'], (float) $data['money'], $data['trade_no']);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Yipay notify rejected: '.$e->getMessage(), [
                    'order_sn' => $data['out_trade_no'],
                    'trade_no' => $data['trade_no'],
                ]);
                return 'fail';
            }
            return 'success';
        }
    }

    public function returnUrl(Request $request)
    {
        $oid = $request->get('order_id');
        $oid = is_scalar($oid) ? trim((string) $oid) : '';
        // 有些易支付太垃了，异步通知还没到就跳转了，导致订单显示待支付，其实已经支付了，所以这里休眠2秒
        sleep(2);
        return redirect(url('detail-order-sn', ['orderSN' => $oid]));
    }

}

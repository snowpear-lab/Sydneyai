<?php
declare(strict_types=1);

namespace App\Controller\Admin\Api;

use App\Controller\Base\API\Manage;
use App\Interceptor\ManageSession;
use App\Interceptor\Owner;
use App\Model\Config;
use App\Model\ManageLog;
use App\Service\FeishuOrder;
use Kernel\Annotation\Interceptor;
use Kernel\Exception\JSONException;

#[Interceptor(ManageSession::class, Interceptor::TYPE_API)]
class Feishu extends Manage
{
    #[Interceptor(Owner::class, Interceptor::TYPE_API)]
    public function save(): array
    {
        $this->requirePost();
        $settings = FeishuOrder::settings();
        $settings['enabled'] = $this->request->unsafePost('enabled') === '1';
        $settings['allow_all_members'] = $this->request->unsafePost('allow_all_members') === '1';
        $values = [];
        foreach (['app_id', 'app_secret', 'chat_id', 'encrypt_key', 'verification_token', 'operators'] as $field) {
            $input = $this->request->unsafePost($field);
            if (!is_string($input) || strlen($input) > ($field === 'operators' ? 4096 : 256)) {
                throw new JSONException('飞书设置格式不正确');
            }
            $values[$field] = trim($input);
        }

        if ($values['app_id'] !== '' && !preg_match('/^cli_[A-Za-z0-9]+$/D', $values['app_id'])) {
            throw new JSONException('请填写有效的飞书 App ID');
        }
        if ($values['chat_id'] !== '' && !preg_match('/^oc_[A-Za-z0-9]+$/D', $values['chat_id'])) {
            throw new JSONException('请填写有效的飞书群 ID');
        }
        $operators = preg_split('/[\s,，]+/u', $values['operators'], -1, PREG_SPLIT_NO_EMPTY);
        if ($operators === false) {
            throw new JSONException('发货人员 Open ID 格式不正确');
        }
        foreach ($operators as $operator) {
            if (!preg_match('/^ou_[A-Za-z0-9]+$/D', $operator)) {
                throw new JSONException('发货人员须使用当前飞书应用下的 Open ID');
            }
        }

        if ($values['app_id'] !== $settings['app_id'] && $values['app_secret'] === '') {
            $settings['app_secret'] = '';
        }
        foreach (['app_secret', 'encrypt_key', 'verification_token'] as $field) {
            if ($values[$field] !== '') {
                $settings[$field] = $values[$field];
            }
        }
        $settings['app_id'] = $values['app_id'];
        $settings['chat_id'] = $values['chat_id'];
        $settings['operators'] = array_values(array_unique($operators));
        if ($settings['enabled']) {
            $this->requireConnection($settings);
        }
        if (($settings['allow_all_members'] || $settings['operators'] !== [])
            && ($settings['encrypt_key'] === '' || $settings['verification_token'] === '')) {
            throw new JSONException('启用卡片发货前请填写回调 Encrypt Key 和 Verification Token');
        }
        if (!Config::putSecret(FeishuOrder::CONFIG_KEY, json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
            throw new JSONException('飞书设置保存失败');
        }
        ManageLog::log($this->getManage(), '[飞书订单通知] 保存通知群和发货权限设置');
        return $this->json(200, '设置已保存');
    }

    #[Interceptor(Owner::class, Interceptor::TYPE_API)]
    public function test(): array
    {
        $this->requirePost();
        $settings = FeishuOrder::settings();
        $this->requireConnection($settings);
        FeishuOrder::test($settings);
        return $this->json(200, '测试消息已发送');
    }

    private function requirePost(): void
    {
        if ($this->request->method() !== 'POST') {
            throw new JSONException('请使用 POST 请求');
        }
    }

    private function requireConnection(array $settings): void
    {
        if ($settings['app_id'] === '' || $settings['app_secret'] === '' || $settings['chat_id'] === '') {
            throw new JSONException('请填写飞书 App ID、App Secret 和群 ID');
        }
    }
}

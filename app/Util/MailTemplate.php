<?php
declare(strict_types=1);

namespace App\Util;

final class MailTemplate
{
    public static function layout(string $title, string $content, ?string $actionText = null, ?string $actionUrl = null): string
    {
        $shopName = self::text((string)\App\Model\Config::get('shop_name'));
        if ($shopName === '') {
            $shopName = 'BSX AI';
        }
        $siteUrl = trim((string)\App\Model\Config::get('domain'));
        if ($siteUrl === '') {
            $siteUrl = Client::getUrl();
        }
        if ($siteUrl !== '' && !preg_match('#^https?://#i', $siteUrl)) {
            $siteUrl = 'https://' . ltrim($siteUrl, '/');
        }
        $siteUrl = rtrim($siteUrl, '/');
        $safeTitle = self::escape($title);
        $safeUrl = self::escape($siteUrl);
        $safeShop = self::escape($shopName);
        $button = '';
        if ($actionText !== null && $actionUrl !== null && $actionUrl !== '' && preg_match('#^https?://#i', $actionUrl)) {
            $button = '<p style="margin:30px 0 0;text-align:center"><a href="' . self::escape($actionUrl)
                . '" style="display:inline-block;padding:14px 32px;border-radius:12px;background:linear-gradient(135deg,#6750a4,#8f6bd8);color:#fff;text-decoration:none;font-size:15px;font-weight:700">'
                . self::escape($actionText) . '</a></p>';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $safeTitle . '</title></head>'
            . '<body style="margin:0;padding:32px 16px;background:#f4f2f8;color:#27242d;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Microsoft YaHei,Arial,sans-serif">'
            . '<div style="max-width:640px;margin:0 auto;background:#fff;border:1px solid #e9e3f1;border-radius:22px;overflow:hidden;box-shadow:0 16px 44px rgba(56,40,92,.08)">'
            . '<div style="padding:30px 38px;background:linear-gradient(135deg,#241b3a,#58408f 58%,#7b58c3);color:#fff">'
            . '<div style="font-size:13px;letter-spacing:3px;opacity:.72;text-transform:uppercase">Welcome to</div>'
            . '<div style="margin-top:8px;font-size:28px;font-weight:800;letter-spacing:1px">' . $safeShop . '</div>'
            . '</div>'
            . '<div style="padding:38px">'
            . '<h1 style="margin:0 0 20px;color:#241b3a;font-size:23px;line-height:1.45">' . $safeTitle . '</h1>'
            . '<div style="color:#514d59;font-size:15px;line-height:1.85;overflow-wrap:anywhere">' . $content . '</div>'
            . $button
            . '</div>'
            . '<div style="padding:20px 38px 26px;border-top:1px solid #eee8f4;background:#faf9fc;color:#8c8794;font-size:12px;line-height:1.8">'
            . '<div style="margin-bottom:4px;color:#554d66;font-weight:700">' . $safeShop . '</div>'
            . '<div>这是一封系统自动发送的邮件，请勿直接回复。</div>'
            . ($siteUrl !== '' ? '<div><a href="' . $safeUrl . '" style="color:#6750a4;text-decoration:none">' . $safeUrl . '</a></div>' : '')
            . '</div></div></body></html>';
    }

    public static function verification(string $caption, string $code, string $notice): string
    {
        $content = '<p style="margin:0 0 24px">' . self::escape($caption) . '</p>'
            . '<div style="margin:28px 0;padding:22px;border-radius:16px;background:#f5f1fd;border:1px solid #e5dcf6;text-align:center">'
            . '<div style="color:#7a718a;font-size:12px;letter-spacing:2px">VERIFICATION CODE</div>'
            . '<div style="margin-top:8px;color:#34245a;font-size:36px;font-weight:800;letter-spacing:9px;font-family:Consolas,Monaco,monospace">'
            . self::escape($code) . '</div></div>'
            . '<p style="margin:0;color:#77717d;font-size:13px">' . self::escape($notice) . '</p>';
        return self::layout('邮箱验证码', $content);
    }

    public static function welcome(string $username, string $email): string
    {
        $siteUrl = trim((string)\App\Model\Config::get('domain'));
        if ($siteUrl === '') {
            $siteUrl = Client::getUrl();
        }
        if ($siteUrl !== '' && !preg_match('#^https?://#i', $siteUrl)) {
            $siteUrl = 'https://' . ltrim($siteUrl, '/');
        }
        $content = '<p style="margin:0 0 18px">亲爱的 <strong style="color:#34245a">' . self::escape($username) . '</strong>，欢迎加入我们。</p>'
            . '<p style="margin:0 0 22px">你的账号已成功创建，绑定的邮箱是 <strong>' . self::escape($email) . '</strong>。现在可以开始浏览商品、管理订单并享受更便捷的服务。</p>'
            . '<div style="padding:18px 20px;border-left:4px solid #7b58c3;border-radius:0 12px 12px 0;background:#f8f6fc;color:#5f586c;font-size:14px;line-height:1.8">'
            . '请妥善保管账号与登录信息；如非本人操作，请及时联系站点管理员。</div>';
        return self::layout('欢迎加入 ' . self::text((string)\App\Model\Config::get('shop_name')), $content, '进入网站', rtrim($siteUrl, '/'));
    }

    private static function text(string $value): string
    {
        return trim(strip_tags($value));
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}

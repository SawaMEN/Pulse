<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';

$action = $_POST['action'] ?? $_GET['action'] ?? '';
if ($action === 'delete') {
    $me = require_api_post($pdo);
    $pdo->prepare('DELETE FROM user_passkeys WHERE id = ? AND user_id = ?')->execute([(int)($_POST['id'] ?? 0), $me['id']]);
    json_response(['ok' => true]);
}

header('Cache-Control: no-store');
$origin = passkey_origin();
if (!$origin) json_response(['ok'=>false,'error'=>'Passkey не настроен'],503);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) json_response(['ok'=>false],403);
if (!check_rate_limit($pdo,'passkeys',client_ip(),40,300)) json_response(['ok'=>false],429);
$register = str_starts_with($action,'register_');
$me = $register ? require_api_auth($pdo) : null;
$uid = (int)($me['id'] ?? 0);
$wa = new \lbuchs\WebAuthn\WebAuthn($config['site_name'],parse_url($origin,PHP_URL_HOST),['none'],true);
if (in_array($action,['register_options','login_options'],true)) {
    $args = $register
        ? $wa->getCreateArgs((string)$uid,$me['username'],$me['full_name'],90,true,true)
        : $wa->getGetArgs([],90,true,true,true,true,true,true);
    $_SESSION['passkey'] = [$wa->getChallenge()->getBinaryString(),time()+90,$uid,$register];
    json_response(['ok'=>true,'options'=>$args->publicKey]);
}
$state = $_SESSION['passkey'] ?? null;
unset($_SESSION['passkey']);
try {
    if (!$state || $state[1]<time() || $state[2]!==$uid || $state[3]!==$register ||
        !in_array($action,['register_verify','login_verify'],true)) throw new RuntimeException();
    $client = passkey_bytes('client_data');
    $data = json_decode($client,true);
    if (($data['origin']??null)!==$origin || ($data['crossOrigin']??false)!==false) throw new RuntimeException();
    $raw = passkey_bytes('credential_id');
    // Keep old, unvalidated registrations separate. Use a fixed-width identifier.
    $id = 'wa2:'.hash('sha256',$raw);
    if ($register) {
        $key = $wa->processCreate($client,passkey_bytes('public_key'),$state[0],true,true);
        if (!hash_equals($key->credentialId,$raw)) throw new RuntimeException();
        $pdo->prepare('INSERT INTO user_passkeys(user_id,credential_id,public_key,label,sign_count) VALUES (?,?,?,?,?)')
            ->execute([$uid,$id,$key->credentialPublicKey,mb_substr((string)($_POST['label']??'Passkey'),0,100),(int)$key->signatureCounter]);
        json_response(['ok'=>true,'message'=>'Ключ добавлен']);
    }
    $pdo->beginTransaction();
    $q=$pdo->prepare('SELECT pk.id AS pkid,pk.public_key,pk.sign_count,u.id,u.lang,u.totp_enabled FROM user_passkeys pk JOIN users u ON u.id=pk.user_id WHERE pk.credential_id=? AND u.is_banned=0 FOR UPDATE');
    $q->execute([$id]);
    $user=$q->fetch();
    if (!$user || passkey_bytes('handle')!==(string)$user['id']) throw new RuntimeException();
    $wa->processGet($client,passkey_bytes('auth_data'),passkey_bytes('signature'),$user['public_key'],$state[0],(int)$user['sign_count'],true,true);
    $pdo->prepare('UPDATE user_passkeys SET sign_count=? WHERE id=?')
        ->execute([$wa->getSignatureCounter()??$user['sign_count'],$user['pkid']]);
    $pdo->commit();
    if ($user['totp_enabled']) {
        $_SESSION['pending_2fa_uid']=(int)$user['id'];
        json_response(['ok'=>true,'redirect'=>base_url('login.php')]);
    }
    complete_user_login($pdo,$user);
    json_response(['ok'=>true,'redirect'=>base_url('index.php')]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok'=>false,'error'=>'Не удалось проверить ключ. Повторите попытку.'],422);
}

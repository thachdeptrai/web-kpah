<?php
// Offline giftcode regression: no production database, accounts, or payment callbacks.
$root = sys_get_temp_dir() . '/kpah-giftcode-smoke-' . bin2hex(random_bytes(6));
if (!mkdir($root, 0700, true)) { fwrite(STDERR, "Cannot create test folder\n"); exit(1); }
define('KP_ROOT', $root);
require dirname(__DIR__) . '/app/includes/giftcodes.php';
$check = function ($ok, $message) {
    if (!$ok) throw new RuntimeException($message);
};
try {
    $check(kp_giftcode_valid_code('KPAH-2026_GIFT'), 'valid code rejected');
    foreach (['', 'a', 'a b', "' OR 1=1", 'đặcbiệt', str_repeat('A', 51)] as $bad) {
        $check(!kp_giftcode_valid_code($bad), 'unsafe code accepted');
    }
    $check(kp_giftcode_valid_item(''), 'empty item should be allowed');
    $check(kp_giftcode_valid_item('DB:12:1:0'), 'game item syntax rejected');
    $check(kp_giftcode_valid_item('EQUIP:12:2:-1:0:0:-1:-1:-1:1:1440:0-500;33-1'), 'EQUIP item syntax rejected');
    $check(kp_giftcode_valid_item('DBO:12:1:0:1:0:0=500;33=1'), 'legacy DBO item syntax rejected');
    $check(!kp_giftcode_valid_item("DB:1:1:1'"), 'SQL meta characters accepted');
    $check(kp_giftcode_option_storage(0)['max'] === 30000, 'atb 0..9 max should match GiftCode.java');
    $check(kp_giftcode_option_storage(15, true)['max'] === 100 && kp_giftcode_option_storage(15, false)['max'] === 10000, 'atb 10..27 percent/flat caps mismatch');
    $check(kp_giftcode_option_storage(43)['max'] === 15, 'skill option max should match GiftCode.java');
    $check(kp_giftcode_option_storage(115)['max'] === 1000, 'option 115..117 max should match GiftCode.java');
    $check(kp_giftcode_option_storage(122) !== null && kp_giftcode_option_storage(123) === null, 'option IDs >= 123 must be excluded to match GiftCode.java');
    $optionMap = [
        0=>['max'=>30000],
        33=>['max'=>127],
        61=>['max'=>30000],
    ];
    $itemMap = [12=>['id'=>12,'name'=>'Test item']];
    $payload = json_encode([[
        'item_id'=>12, 'quantity'=>2, 'minutes'=>1440, 'lock'=>1, 'magic'=>0,
        'options'=>[['id'=>33,'param'=>1],['id'=>0,'param'=>500]],
    ]]);
    $rewards = kp_giftcode_validate_reward_payload($payload, $itemMap, $optionMap, true);
    $serialized = kp_giftcode_serialize_rewards($rewards);
    $check($serialized === 'EQUIP:12:2:-1:0:0:-1:-1:-1:1:1440:0-500;33-1', 'canonical EQUIP serialization mismatch');
    $parsed = kp_giftcode_parse_rewards($serialized.',PT:4:10', $itemMap);
    $check(count($parsed['rewards']) === 1 && $parsed['rewards'][0]['options'][1]['id'] === 33 && $parsed['rewards'][0]['lock'] === 1, 'EQUIP parser round-trip failed');
    $check($parsed['legacy'] === ['PT:4:10'], 'legacy token was not preserved');
    $lockOnly = kp_giftcode_validate_reward_payload(json_encode([[
        'item_id'=>12, 'quantity'=>1, 'minutes'=>0, 'lock'=>1, 'magic'=>0, 'options'=>[],
    ]]), $itemMap, $optionMap, true);
    $check(kp_giftcode_serialize_rewards($lockOnly) === 'EQUIP:12:1:-1:0:0:-1:-1:-1:1:0', 'EQUIP lock-only token should omit trailing colon');
    $lockOnlyParsed = kp_giftcode_parse_rewards('EQUIP:12:1:-1:0:0:-1:-1:-1:1:0', $itemMap);
    $check(count($lockOnlyParsed['rewards']) === 1 && $lockOnlyParsed['rewards'][0]['options'] === [] && $lockOnlyParsed['rewards'][0]['lock'] === 1, 'EQUIP lock-only parser failed');
    $legacyDbo = kp_giftcode_parse_rewards('DBO:12:2:1440:1:0:0=500;33=1', $itemMap);
    $check(count($legacyDbo['rewards']) === 1 && kp_giftcode_serialize_rewards($legacyDbo['rewards']) === 'EQUIP:12:2:-1:0:0:-1:-1:-1:1:1440:0-500;33-1', 'legacy DBO should upgrade cleanly to EQUIP');
    $swingEquip = kp_giftcode_parse_rewards('EQUIP:12:1:0:2:15:1:3:1:1:0:0-500', $itemMap);
    $check($swingEquip['rewards'] === [] && $swingEquip['legacy'] === ['EQUIP:12:1:0:2:15:1:3:1:1:0:0-500'], 'Swing EQUIP with plus/hang/he/color must stay preserved in legacy');
    $knownOnly = kp_giftcode_parse_rewards('DB:999:1:0,PT:4:10', $itemMap);
    $check($knownOnly['rewards'] === [], 'unknown DB item was exposed as editable');
    $check($knownOnly['legacy'] === ['DB:999:1:0', 'PT:4:10'], 'unknown legacy item was not preserved');
    $defaultOnly = kp_giftcode_validate_reward_payload(json_encode([[
        'item_id'=>12, 'quantity'=>1, 'minutes'=>0, 'lock'=>0, 'magic'=>0, 'options'=>[],
    ]]), $itemMap, $optionMap, false);
    $check(kp_giftcode_serialize_rewards($defaultOnly) === 'DB:12:1:0', 'default item must retain legacy DB format');
    try {
        kp_giftcode_validate_reward_payload(json_encode([[
            'item_id'=>12, 'quantity'=>101, 'minutes'=>0, 'lock'=>0, 'magic'=>0,
            'options'=>[['id'=>0,'param'=>10]],
        ]]), $itemMap, $optionMap, true);
        $check(false, 'EQUIP quantity > 100 accepted');
    } catch (RuntimeException $expected) {}
    try {
        kp_giftcode_validate_reward_payload(json_encode([[
            'item_id'=>12, 'quantity'=>1, 'minutes'=>0, 'lock'=>0, 'magic'=>0,
            'options'=>[['id'=>123,'param'=>1]],
        ]]), $itemMap, $optionMap + [123=>['max'=>100]], true);
        $check(false, 'unsupported option ID >= 123 accepted');
    } catch (RuntimeException $expected) {}
    try {
        kp_giftcode_validate_reward_payload(json_encode([[
            'item_id'=>999, 'quantity'=>1, 'minutes'=>0, 'lock'=>0, 'magic'=>0, 'options'=>[],
        ]]), $itemMap, $optionMap, true);
        $check(false, 'unknown item accepted');
    } catch (RuntimeException $expected) {}
    try {
        kp_giftcode_validate_reward_payload(json_encode([[
            'item_id'=>12, 'quantity'=>1, 'minutes'=>0, 'lock'=>0, 'magic'=>2, 'options'=>[],
        ]]), $itemMap, $optionMap, true);
        $check(false, 'unsupported magic mode accepted');
    } catch (RuntimeException $expected) {}
    try {
        kp_giftcode_validate_reward_payload(json_encode([[
            'item_id'=>12, 'quantity'=>1, 'minutes'=>0, 'lock'=>0, 'magic'=>0,
            'options'=>[['id'=>33,'param'=>128]],
        ]]), $itemMap, $optionMap, true);
        $check(false, 'byte overflow accepted');
    } catch (RuntimeException $expected) {}
    $check(kp_giftcode_catalog_read() === [], 'new instance is not empty');
    kp_giftcode_catalog_set(123, ['public'=>true, 'title'=>'Quà khai mở', 'description'=>'Nhập trong game']);
    $data = kp_giftcode_catalog_read();
    $check(!empty($data['123']['public']) && $data['123']['title']==='Quà khai mở', 'catalog entry not persisted');
    kp_giftcode_catalog_set(123, null);
    $check(kp_giftcode_catalog_read() === [], 'catalog entry not removed');
    // Ensure only published DB entries are exposed, and inactive/zero-use never leak.
    kp_giftcode_catalog_set(100, ['public'=>true,'title'=>'A','description'=>'']);
    kp_giftcode_catalog_set(101, ['public'=>true,'title'=>'B','description'=>'']);
    kp_giftcode_catalog_set(102, ['public'=>false,'title'=>'C','description'=>'']);
    // Fake PDO-compatible query object: tests selection without requiring SQLite or DB.
    $statement = new class {
        public $ids = [];
        public function execute($params) { $this->ids = $params; }
        public function fetchAll($mode) {
            $data = [
                100=>['id'=>100,'giftcode'=>'ACTIVE','xu'=>100,'luong'=>0,'luongLock'=>0,'item'=>null,'limit_use'=>5],
                101=>['id'=>101,'giftcode'=>'EXPIRED','xu'=>0,'luong'=>0,'luongLock'=>0,'item'=>null,'limit_use'=>0],
                102=>['id'=>102,'giftcode'=>'HIDDEN','xu'=>0,'luong'=>0,'luongLock'=>0,'item'=>null,'limit_use'=>9]
            ];
            $found=[];
            foreach ($this->ids as $id) {
                if (isset($data[$id]) && $data[$id]['limit_use']>0) $found[]=$data[$id];
            }
            return $found;
        }
    };
    $pdo = new class($statement) {
        private $statement;
        public function __construct($statement) { $this->statement=$statement; }
        public function prepare($sql) {
            if (strpos($sql,'type = 0 AND limit_use > 0')===false) throw new RuntimeException('Active-only SQL filter absent');
            return $this->statement;
        }
    };
    $rows=kp_giftcode_public_list($pdo,8);
    $check(count($rows)===1 && $rows[0]['giftcode']==='ACTIVE', 'hidden/exhausted giftcode leaked');
    echo "Giftcode smoke PASS\n";
} finally {
    foreach (glob($root.'/storage/giftcode/*') ?: [] as $file) @unlink($file);
    @rmdir($root.'/storage/giftcode');
    @rmdir($root.'/storage');
    @rmdir($root);
}

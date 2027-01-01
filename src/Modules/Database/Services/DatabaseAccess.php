<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Native privileges remain authoritative. Server-wide operations require explicit profile opt-in. */
final class DatabaseAccess
{
    private const RIGHTS = ['SELECT','INSERT','UPDATE','DELETE','REFERENCES'];
    private const ACTIONS = ['createRole','createUser','grant','revoke','assign','unassign','rotate','lock','unlock','grantScope','revokeScope'];

    public static function dispatch(PDO $pdo, #[\SensitiveParameter] array $profile, string $operation,
        #[\SensitiveParameter] array $input, callable $lookup): array
    {
        $driver = $profile['driver'] ?? 'mysql';
        $pg = $driver==='pgsql';
        $mysql = $driver==='mysql';
        $editable = ($mysql || $pg) && ($profile['manageAccess'] ?? false);
        if ($operation!=='access' && !$editable) throw new RuntimeException('Access changes require an administrator-enabled server profile.',403);
        if ($driver==='sqlite') return ['editable'=>false,'engine'=>'sqlite','accounts'=>[],'memberships'=>[],'grants'=>[],
            'identity'=>$profile['schema'],'notice'=>'SQLite access follows workspace and operating system file permissions. This connection enforces foreign keys and rejects linked database files.'];
        $maria = $mysql && stripos($pdo->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB')!==false;
        $schema = $profile['namespace'] ?? $profile['schema'];
        $identity = $pdo->query($pg?'SELECT current_user':'SELECT CURRENT_USER()')->fetchColumn();
        $fetch = static function ($sql,$params=[]) use ($pdo) {
            $statement = $pdo->prepare($sql);
            $statement->execute($params);
            return $statement->fetchAll(PDO::FETCH_ASSOC);
        };
        $accounts = $memberships = [];
        $notice = 'Direct table grants visible to this connection. Inherited, database-wide and ownership rights may still apply.';
        if ($editable) {
            if ($pg) {
                $accounts = $fetch("SELECT rolname AS name,'' AS host,CASE WHEN rolcanlogin THEN 'Login' ELSE 'Role' END AS kind
                    FROM pg_roles WHERE rolname NOT LIKE 'pg\\_%' AND NOT rolsuper AND NOT rolcreaterole AND NOT rolreplication
                    AND NOT rolbypassrls AND rolname<>current_user ORDER BY rolname LIMIT 501");
                $memberships = $fetch("SELECT m.rolname AS member,r.rolname AS role_name FROM pg_auth_members a
                    JOIN pg_roles m ON a.member=m.oid JOIN pg_roles r ON a.roleid=r.oid
                    WHERE r.rolname NOT LIKE 'pg\\_%' ORDER BY 1,2 LIMIT 501");
            } else {
                $kind = $maria ? (empty($profile['unlockLogins']) ? "IF(is_role='Y','Role','Login')" : "IF(is_role='Y','Role',IF(EXISTS(SELECT 1 FROM mysql.global_priv p
                    WHERE p.User=u.User AND p.Host=u.Host AND JSON_VALUE(p.Priv,'$.account_locked') IN ('true','1')),'Locked','Login'))") : "IF(account_locked='Y','Locked / role','Login')";
                $accounts = $fetch("SELECT User AS name,Host AS host,$kind AS kind FROM mysql.user u
                    WHERE User<>'' AND User<>'root' AND User NOT LIKE 'mysql.%' AND User NOT IN ('mariadb.sys','mysql')
                    AND CONCAT(User,'@',Host)<>CURRENT_USER() AND Super_priv='N' AND Grant_priv='N' ORDER BY User,Host LIMIT 501");
                $memberships = $fetch($maria
                    ? "SELECT CONCAT(User,IF(Host='','',CONCAT('@',Host))) AS member,Role AS role_name FROM mysql.roles_mapping ORDER BY 1,2 LIMIT 501"
                    : "SELECT CONCAT(TO_USER,'@',TO_HOST) AS member,CONCAT(FROM_USER,'@',FROM_HOST) AS role_name FROM mysql.role_edges ORDER BY 1,2 LIMIT 501");
            }
            if (count($accounts)>500 || count($memberships)>500) $notice .= ' Showing the first 500 accounts and memberships.';
            $memberships = array_slice($memberships,0,500);
            $accounts = array_slice($accounts,0,500);
            foreach ($accounts as &$row) {
                $login = $row['name'].($pg ? '' : '@'.$row['host']);
                if ($row['kind']!=='Login' && !($maria && $row['kind']==='Role')
                    && in_array($login,$profile['unlockLogins'] ?? [],true)
                    && count($memberships)<500 && !in_array($login,array_column($memberships,'role_name'),true)) {
                    $row['kind'] = 'Locked login';
                }
                $row['id'] = hash('sha256',serialize($row));
            }
            unset($row);
        } else {
            $notice .= ' Account administration requires manageAccess on a server-managed connection.';
        }
        $table = $input['table'] ?? '';
        $grants = [];
        if ($table!=='') {
            if (!DatabaseConnections::validIdentifier($table)) throw new RuntimeException('Select a table.',400);
            if ($mysql && $editable) {
                $grants = $fetch("SELECT CONCAT(User,IF(Host='', '', CONCAT('@',Host))) AS account,Table_priv AS privilege_name
                    FROM mysql.tables_priv WHERE BINARY Db=BINARY ? AND BINARY Table_name=BINARY ? ORDER BY 1 LIMIT 500",[$schema,$table]);
            } else {
                $grants = $fetch('SELECT GRANTEE AS account, PRIVILEGE_TYPE AS privilege_name, IS_GRANTABLE AS grantable
                    FROM information_schema.table_privileges WHERE ' . ($pg ? 'table_schema=? AND table_name=?' : 'BINARY TABLE_SCHEMA=BINARY ? AND BINARY TABLE_NAME=BINARY ?')
                    . ' ORDER BY 1,2 LIMIT 500',[$schema,$table]);
            }
        }
        $engine = $pg ? 'pgsql' : ($maria?'mariadb':'mysql');
        $inherited = [];
        if ($operation==='access' && $editable && $table!=='') {
            $members = [];
            foreach ($memberships as $edge) $members[$edge['role_name']][] = $edge['member'];
            // Breadth first, one shortest visible path per grant and recipient. Bound even cyclic role graphs.
            foreach ($grants as $row) {
                $root = $row['account'];
                $seen = [$root=>true];
                $queue = [[$root,[$root]]];
                for ($i=0;isset($queue[$i]);++$i) {
                    [$role,$path] = $queue[$i];
                    foreach ($members[$role] ?? [] as $member) {
                        if (isset($seen[$member])) continue;
                        if (count($inherited)>=500) {
                            $notice .= ' Showing up to 500 inherited grants.';
                            break 3;
                        }
                        $seen[$member] = true;
                        $inherited[] = ['account'=>$member,'via_role'=>implode(' → ',array_reverse($path)),'privilege'=>$row['privilege_name']];
                        $queue[] = [$member,[...$path,$member]];
                    }
                }
            }
            $notice .= ' One visible membership path per grant. Activation, inheritance settings, broader grants, policies and ownership can change effective access.';
        }
        $catalog = compact('engine','identity','editable','accounts','memberships','grants','notice') + ['rights'=>self::RIGHTS];
        if ($operation==='access') {
            $defaults = $owners = [];
            if ($editable && $pg) {
                $defaults = $fetch("SELECT pg_get_userbyid(d.defaclrole) AS creator,
                    COALESCE(n.nspname,'All schemas') AS scope,CASE d.defaclobjtype WHEN 'r' THEN 'Table'
                    WHEN 'S' THEN 'Sequence' WHEN 'f' THEN 'Routine' WHEN 'T' THEN 'Type' WHEN 'n' THEN 'Schema'
                    ELSE d.defaclobjtype::text END AS kind,CASE WHEN a.grantee=0 THEN 'PUBLIC' ELSE pg_get_userbyid(a.grantee) END AS recipient,
                    a.privilege_type AS privilege,CASE WHEN a.is_grantable THEN 'Yes' ELSE 'No' END AS grantable
                    FROM pg_default_acl d LEFT JOIN pg_namespace n ON n.oid=d.defaclnamespace
                    CROSS JOIN LATERAL aclexplode(d.defaclacl) a WHERE n.nspname=? OR d.defaclnamespace=0
                    ORDER BY 1,2,3,4,5 LIMIT 500",[$schema]);
                $owners = $fetch("SELECT c.relname AS relation,pg_get_userbyid(c.relowner) AS owner,
                    CASE WHEN pg_has_role(c.relowner,'USAGE') THEN 'Yes' ELSE 'No' END AS owner_rights_active,
                    CASE WHEN c.relrowsecurity THEN 'Enabled' ELSE 'Off' END AS row_security
                    FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
                    WHERE n.nspname=? AND c.relkind IN ('r','p','v','m') ORDER BY 1 LIMIT 500",[$schema]);
            } elseif ($editable) {
                try {
                    $defaults = $fetch($maria
                        ? "SELECT CONCAT(User,'@',Host) AS login,default_role AS role_name FROM mysql.user
                            WHERE COALESCE(default_role,'')<>'' ORDER BY 1,2 LIMIT 500"
                        : "SELECT CONCAT(USER,'@',HOST) AS login,CONCAT(DEFAULT_ROLE_USER,'@',DEFAULT_ROLE_HOST) AS role_name
                            FROM mysql.default_roles ORDER BY 1,2 LIMIT 500");
                } catch (\PDOException) {
                    $catalog['notice'] .= ' Default roles are unavailable with this server version or account.';
                }
            }
            return $catalog + compact('inherited','defaults','owners');
        }
        $action = $input['action'] ?? '';
        if (!in_array($action,self::ACTIONS,true)) throw new RuntimeException('Choose a supported access action.',400);
        $quote = $pg ? TableData::identifier(...) : MySqlBrowser::quote(...);
        $account = static function ($row) use ($pg,$maria,$quote,$pdo) {
            return $pg || ($maria && $row['kind']==='Role') ? $quote($row['name'])
                : $pdo->quote($row['name']) . '@' . $pdo->quote($row['host']);
        };
        $revision = null;
        $passwordPrefix = null;
        if ($action==='createRole' || $action==='createUser') {
            $name = $input['name'] ?? null;
            $login = $action==='createUser';
            if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D',$name)
                || preg_match('/^(pg_|mysql|mariadb|root$|postgres$|public$|current_user$|session_user$)/',$name)) {
                throw new RuntimeException('Use a non-system name with up to 32 lowercase letters, numbers or underscores.',400);
            }
            $host = $pg || !$login ? '' : ($input['host'] ?? '');
            if ($mysql && $login && (!is_string($host) || !preg_match('/^[a-z0-9][a-z0-9.-]{0,119}$/iD',$host))) {
                throw new RuntimeException('Use one explicit login host without wildcards.',400);
            }
            $target = $pg || ($maria && !$login) ? $quote($name) : $pdo->quote($name).'@'.$pdo->quote($login?$host:'%');
            $passwordPrefix = "CREATE USER $target" . ($pg?' PASSWORD ':' IDENTIFIED BY ');
            $sql = $login ? $passwordPrefix . "'[provided on apply]'"
                : "CREATE ROLE $target";
        } else {
            $resolve = static function ($index) use ($accounts) {
                foreach ($accounts as $row) if ($row['id']===$index) return $row;
                throw new RuntimeException('Select a listed account.',400);
            };
            $recipient = $resolve($input['account'] ?? null);
            $target = $account($recipient);
            $grant = in_array($action,['grant','assign'],true);
            if (in_array($action,['rotate','lock','unlock'],true)) {
                $unlock = $action==='unlock';
                if ($recipient['kind']!==($unlock?'Locked login':'Login')) throw new RuntimeException('Choose an eligible login. Unlock requires explicit server authorization.',400);
                $passwordPrefix = "ALTER USER $target".($pg?' PASSWORD ':' IDENTIFIED BY ');
                $sql = $action==='rotate' ? $passwordPrefix."'[provided on apply]'"
                    : ($pg?"ALTER ROLE $target ".($unlock?'LOGIN':'NOLOGIN'):"ALTER USER $target ACCOUNT ".($unlock?'UNLOCK':'LOCK'));
            } elseif (in_array($action,['grantScope','revokeScope'],true)) {
                $scope = $quote($schema);
                if (!$pg && strpbrk($schema,'_%')!==false) throw new RuntimeException('Use table grants when a database name contains grant wildcards.',400);
                $object = $pg ? "USAGE ON SCHEMA $scope" : "SELECT ON $scope.*";
                $grant = $action==='grantScope';
            } elseif (in_array($action,['assign','unassign'],true)) {
                $role = $resolve($input['role'] ?? null);
                if (!in_array($role['kind'],['Role','Locked / role'],true) || $recipient['kind']!=='Login') throw new RuntimeException('Choose a login and a role.',400);
                $object = $account($role);
            } else {
                $rights = is_string($input['rights'] ?? null) ? json_decode($input['rights'],true,3) : null;
                if (!is_array($rights) || !array_is_list($rights) || !$rights || count($rights)>count(self::RIGHTS)) {
                    throw new RuntimeException('Select at least one table privilege.',400);
                }
                foreach ($rights as $right) if (!in_array($right,self::RIGHTS,true)) throw new RuntimeException('Invalid table privilege.',400);
                if (!$table) throw new RuntimeException('Choose a base table.',400);
                $structure = $lookup($table);
                $revision = $structure['revision'] ?? hash('sha256',serialize($structure));
                $object = implode(', ',array_unique($rights)) . ' ON ' . $quote($schema) . '.' . $quote($table);
            }
            if (isset($object)) $sql = $grant ? "GRANT $object TO $target" : "REVOKE $object FROM $target";
        }
        $token = hash('sha256',serialize([$input['scope'],$sql,$catalog,$revision]));
        if ($operation==='accessPreview') return ['sql'=>$sql.';','token'=>$token];
        if (!is_string($input['preview'] ?? null) || !hash_equals($token,$input['preview'])) throw new RuntimeException('Access details changed. Review again.',409);
        if ($action==='createUser' || $action==='rotate') {
            $secret = $input['password'] ?? null;
            if (!is_string($secret) || strlen($secret)<14 || strlen($secret)>128 || !preg_match('/^[\x20-\x7e]+$/D',$secret)
                || preg_match('/^(md5|SCRAM-SHA-256)/i',$secret)) throw new RuntimeException('Use 14–128 printable ASCII characters for a new password.',400);
            $sql = $passwordPrefix . $pdo->quote($secret);
        }
        $pdo->exec($sql);
        return ['applied'=>true];
    }
}

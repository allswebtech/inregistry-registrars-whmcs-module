<?php

// Minimal stand-ins for the parts of WHMCS the module touches.

namespace WHMCS\Domains {
    class Domain
    {
        private $domain;

        public function __construct($domain, $tld = null, $exceptions = true)
        {
            $this->domain = $tld === null ? (string) $domain : $domain . '.' . ltrim($tld, '.');
        }

        public function getDomain($idn = true)
        {
            return $this->domain;
        }
    }
}

namespace WHMCS {
    class Carbon
    {
        private $dt;

        public static function createFromFormat($format, $time, $tz = null)
        {
            $dt = \DateTime::createFromFormat($format, $time, new \DateTimeZone('UTC'));
            if ($dt === false) {
                throw new \InvalidArgumentException("Bad date {$time} for {$format}");
            }
            $c = new self();
            $c->dt = $dt;
            return $c;
        }

        public function toDateString()
        {
            return $this->dt->format('Y-m-d');
        }
    }
}

namespace WHMCS\Exception\Module {
    class InvalidConfiguration extends \Exception
    {
    }
}

namespace WHMCS\Database {
    /** In-memory stand-in for the Illuminate query and schema builders WHMCS exposes. */
    class Capsule
    {
        public static $tables = [];
        /** table name => list of [method, args] of its create() blueprint */
        public static $schemas = [];
        /** set to an exception to make the next schema()->create() fail */
        public static $failCreate = null;
        /**
         * 'index' or 'unique': like Illuminate (CREATE TABLE, then one ALTER per index),
         * the table is created and the first such index ALTER fails, with every index after it.
         */
        public static $failAlter = null;
        /** called at the start of create(): a parallel request creating the table */
        public static $beforeCreate = null;

        /** table name => Throwable thrown by table($name) (a database failure) */
        public static $failTable = [];

        public static function table($name)
        {
            if (isset(self::$failTable[$name])) {
                throw self::$failTable[$name];
            }
            return new CapsuleQuery($name);
        }

        public static function schema()
        {
            return new CapsuleSchema();
        }

        public static function connection()
        {
            return new CapsuleConnection();
        }
    }

    class CapsuleConnection
    {
        /** Only SHOW INDEX FROM `table`, answered from the blueprint calls. */
        public function select($sql, array $bindings = [])
        {
            if (!preg_match('/^SHOW INDEX FROM `(\w+)`$/', trim($sql), $m)) {
                throw new \InvalidArgumentException("stub cannot run: {$sql}");
            }
            if (!isset(Capsule::$schemas[$m[1]])) {
                throw new \RuntimeException("SQLSTATE[42S02]: Base table or view not found: 1146 Table '{$m[1]}' doesn't exist");
            }
            $rows = [];
            foreach (Capsule::$schemas[$m[1]] as $call) {
                if (!in_array($call[0], ['increments', 'unique', 'index'], true)) {
                    continue;
                }
                $columns = (array) $call[1][0];
                $key = $call[0] === 'increments' ? 'PRIMARY' : $m[1] . '_' . implode('_', $columns) . '_' . $call[0];
                foreach (array_values($columns) as $i => $column) {
                    $rows[] = (object) ['Table' => $m[1], 'Non_unique' => $call[0] === 'index' ? 1 : 0, 'Key_name' => $key,
                        'Seq_in_index' => $i + 1, 'Column_name' => $column];
                }
            }
            return $rows;
        }
    }

    class CapsuleSchema
    {
        public function hasTable($name)
        {
            return isset(Capsule::$schemas[$name]);
        }

        public function create($name, callable $fn)
        {
            if (Capsule::$beforeCreate !== null) {
                $hook = Capsule::$beforeCreate;
                Capsule::$beforeCreate = null;
                $hook();
            }
            if (Capsule::$failCreate !== null) {
                $e = Capsule::$failCreate;
                Capsule::$failCreate = null;
                throw $e;
            }
            if (isset(Capsule::$schemas[$name])) {
                throw new \RuntimeException("SQLSTATE[42S01]: Base table or view already exists: 1050 Table '{$name}' already exists");
            }
            $blueprint = new CapsuleBlueprint();
            $fn($blueprint);
            $calls = $blueprint->calls;
            $failed = false;
            if (Capsule::$failAlter !== null) {
                $kept = [];
                foreach ($calls as $call) {
                    if (in_array($call[0], ['unique', 'index'], true) && ($failed || $call[0] === Capsule::$failAlter)) {
                        $failed = true;
                        continue;
                    }
                    $kept[] = $call;
                }
                $calls = $kept;
                Capsule::$failAlter = null;
            }
            Capsule::$schemas[$name] = $calls;
            Capsule::$tables[$name] = Capsule::$tables[$name] ?? [];
            if ($failed) {
                throw new \RuntimeException('SQLSTATE[42000]: Syntax error or access violation: 1071 Specified key was too long; max key length is 767 bytes');
            }
        }
    }

    class CapsuleBlueprint
    {
        public $calls = [];

        public function __call($method, $args)
        {
            $this->calls[] = [$method, $args];
            return $this;
        }
    }

    class CapsuleQuery
    {
        private $name;
        private $where = [];
        private $order = [];
        private $limit = null;

        public function __construct($name)
        {
            $this->name = $name;
        }

        public function where($column, $op, $value = null)
        {
            if (func_num_args() === 2) {
                $value = $op;
                $op = '=';
            }
            $this->where[] = [$column, $op, $value];
            return $this;
        }

        public function orderBy($column, $direction = 'asc')
        {
            $this->order[] = [$column, strtolower($direction)];
            return $this;
        }

        public function limit($n)
        {
            $this->limit = (int) $n;
            return $this;
        }

        private function rows()
        {
            $out = [];
            foreach (Capsule::$tables[$this->name] ?? [] as $i => $row) {
                $ok = true;
                foreach ($this->where as $w) {
                    list($c, $op, $v) = $w;
                    $have = $row[$c] ?? null;
                    switch ($op) {
                        case '=': $ok = $ok && $have !== null && $have == $v; break;
                        case '!=': $ok = $ok && $have != $v; break;
                        case '>=': $ok = $ok && $have !== null && $have >= $v; break;
                        case '<=': $ok = $ok && $have !== null && $have <= $v; break;
                        case '>': $ok = $ok && $have !== null && $have > $v; break;
                        case '<': $ok = $ok && $have !== null && $have < $v; break;
                        default: throw new \InvalidArgumentException("operator {$op}");
                    }
                }
                if ($ok) {
                    $out[$i] = $row;
                }
            }
            foreach (array_reverse($this->order) as $o) {
                uasort($out, function ($a, $b) use ($o) {
                    $cmp = ($a[$o[0]] ?? null) <=> ($b[$o[0]] ?? null);
                    return $o[1] === 'desc' ? -$cmp : $cmp;
                });
            }
            if ($this->limit !== null) {
                $out = array_slice($out, 0, $this->limit, true);
            }
            return $out;
        }

        public function value($column)
        {
            $rows = $this->rows();
            $row = reset($rows);
            return $row === false ? null : ($row[$column] ?? null);
        }

        public function first($columns = ['*'])
        {
            $rows = $this->rows();
            $row = reset($rows);
            return $row === false ? null : (object) $row;
        }

        public function get($columns = ['*'])
        {
            return array_values(array_map(function ($row) {
                return (object) $row;
            }, $this->rows()));
        }

        public function count()
        {
            return count($this->rows());
        }

        public function insertGetId(array $values)
        {
            if (!isset(Capsule::$schemas[$this->name]) && strpos($this->name, 'mod_') === 0) {
                throw new \RuntimeException("Table {$this->name} does not exist");
            }
            // UNIQUE keys declared with $table->unique('column') (NULL never conflicts, as in MySQL).
            foreach (Capsule::$schemas[$this->name] ?? [] as $call) {
                if ($call[0] === 'unique' && isset($values[$call[1][0]]) && $values[$call[1][0]] !== null) {
                    foreach (Capsule::$tables[$this->name] ?? [] as $row) {
                        if (($row[$call[1][0]] ?? null) === $values[$call[1][0]]) {
                            throw new \RuntimeException("SQLSTATE[23000]: Duplicate entry '{$values[$call[1][0]]}' for key '{$call[1][0]}'");
                        }
                    }
                }
            }
            $id = 1;
            foreach (Capsule::$tables[$this->name] ?? [] as $row) {
                $id = max($id, (int) ($row['id'] ?? 0) + 1);
            }
            Capsule::$tables[$this->name][] = array_merge(['id' => $id], $values);
            return $id;
        }

        public function delete()
        {
            $rows = $this->rows();
            foreach (array_keys($rows) as $i) {
                unset(Capsule::$tables[$this->name][$i]);
            }
            return count($rows);
        }

        public function update(array $values)
        {
            $rows = $this->rows();
            foreach (array_keys($rows) as $i) {
                Capsule::$tables[$this->name][$i] = array_merge(Capsule::$tables[$this->name][$i], $values);
            }
            return count($rows);
        }
    }
}

namespace WHMCS\Domain\Registrar {
    class Domain
    {
        const STATUS_ACTIVE = "Active";
        const STATUS_ARCHIVED = "Archived";
        const STATUS_DELETED = "Deleted";
        const STATUS_EXPIRED = "Expired";
        const STATUS_INACTIVE = "InActive";
        const STATUS_SUSPENDED = "Suspended";
        const STATUS_PENDING_DELETE = "Pending Delete Restorable";

        const BOOLEAN_SETTERS = [
            'setTransferLock', 'setRestorable', 'setIdProtectionStatus', 'setDnsManagementStatus',
            'setEmailForwardingStatus', 'setIsIrtpEnabled', 'setIrtpOptOutStatus', 'setIrtpTransferLock',
            'setDomainContactChangePending', 'setPendingSuspension',
        ];
        const OTHER_SETTERS = [
            'setDomain', 'setNameservers', 'setRegistrationStatus', 'setRegistrantEmailAddress',
            'setIrtpVerificationTriggerFields', 'setRenewBeforeExpiration',
        ];

        public $values = [];

        public function __call($name, $args)
        {
            if (in_array($name, self::BOOLEAN_SETTERS, true)) {
                if (!is_bool($args[0] ?? null)) {
                    throw new \TypeError("{$name} expects a boolean");
                }
            } elseif (!in_array($name, self::OTHER_SETTERS, true)) {
                throw new \BadMethodCallException("Unknown method {$name}");
            }
            $this->values[substr($name, 3)] = $args[0] ?? null;
            return $this;
        }

        public function setExpiryDate(?\WHMCS\Carbon $date = null)
        {
            $this->values['ExpiryDate'] = $date;
            return $this;
        }

        public function setTransferLockExpiryDate(?\WHMCS\Carbon $date = null)
        {
            $this->values['TransferLockExpiryDate'] = $date;
            return $this;
        }

        public function setDomainContactChangeExpiryDate(?\WHMCS\Carbon $date = null)
        {
            $this->values['DomainContactChangeExpiryDate'] = $date;
            return $this;
        }
    }
}

namespace {
    $GLOBALS['__modulelog'] = [];
    $GLOBALS['__clients'] = [];

    function logModuleCall($module, $action, $requeststring, $responsedata, $processeddata = '', $replacevars = [])
    {
        $GLOBALS['__modulelog'][] = [
            'module' => $module,
            'action' => $action,
            'request' => $requeststring,
            'response' => $responsedata,
            'replace' => $replacevars,
        ];
    }

    function injectDomainObjectIfNecessary($params)
    {
        if (empty($params['domainObj']) && !empty($params['sld']) && !empty($params['tld'])) {
            $params['domainObj'] = new \WHMCS\Domains\Domain($params['sld'], $params['tld']);
        }
        return $params;
    }

    function getClientsDetails($userid = 0)
    {
        return $GLOBALS['__clients'][$userid] ?? [];
    }
}

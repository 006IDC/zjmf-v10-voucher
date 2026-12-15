<?php
namespace think\facade {
    final class Db {
        public static $pdo;
        public static function name($name){return new \VoucherMemoryQuery($name);}
        public static function transaction($fn){$outer=self::$pdo->inTransaction();if(!$outer)self::$pdo->beginTransaction();try{$r=$fn();if(!$outer)self::$pdo->commit();return $r;}catch(\Throwable $e){if(!$outer)self::$pdo->rollBack();throw $e;}}
    }
}
namespace {
    final class VoucherMemoryQuery {
        private $from,$terms=[],$fields='*',$joins=[],$sort='',$limit='',$distinct='';
        public function __construct($table=''){$this->from=in_array($table,['order','transaction'],true)?'"'.$table.'"':$table;}
        public function alias($alias){$this->from.=' '.$alias;return $this;}
        public function join($table,$on){$this->joins[]='JOIN '.($table==='order o'?'"order" o':$table).' ON '.$on;return $this;}
        public function leftJoin($table,$on){$this->joins[]='LEFT JOIN '.(['transaction t'=>'"transaction" t','order o'=>'"order" o'][$table]??$table).' ON '.$on;return $this;}
        private function term($bool,$field,$op,$value,$argc){if($field instanceof \Closure){$q=new self();$field($q);$term='('.$q->predicate().')';}else{if($argc===2){$value=$op;$op='=';}$term=$field.' '.$op.' '.(strtolower($op)==='in'?'('.implode(',',array_map([\think\facade\Db::$pdo,'quote'],$value)).')':\think\facade\Db::$pdo->quote((string)$value));}$this->terms[]=($this->terms?$bool.' ':'').$term;return $this;}
        public function where($f,$op=null,$v=null){return $this->term('AND',$f,$op,$v,func_num_args());}
        public function whereOr($f,$op=null,$v=null){return $this->term('OR',$f,$op,$v,func_num_args());}
        public function whereIn($f,$v){return $this->where($f,'in',$v);}
        public function whereNull($f){$this->terms[]=($this->terms?'AND ':'').$f.' IS NULL';return $this;}
        public function field($f){$this->fields=$f;return $this;}
        public function order($f,$dir=''){$this->sort=' ORDER BY '.$f.' '.$dir;return $this;}
        public function limit($n){$this->limit=' LIMIT '.(int)$n;return $this;}
        public function page($page,$limit){$this->limit=' LIMIT '.(int)$limit.' OFFSET '.(((int)$page-1)*(int)$limit);return $this;}
        public function whereLike($f,$v){return $this->where($f,'LIKE',$v);}
        public function lock($v){return $this;}
        public function getTable(){return $this->from;}
        public function getConnection(){return new class {
            public function getPdo(){ return \think\facade\Db::$pdo; }
        };}
        public function distinct($v){$this->distinct=$v?'DISTINCT ':'';return $this;}
        public function predicate(){return implode(' ',$this->terms);}
        private function suffix(){return ($this->terms?' WHERE '.$this->predicate():'').$this->sort.$this->limit;}
        public function select(){$rows=\think\facade\Db::$pdo->query('SELECT '.$this->distinct.$this->fields.' FROM '.$this->from.' '.implode(' ',$this->joins).$this->suffix())->fetchAll(\PDO::FETCH_ASSOC);return new class($rows){private $rows;public function __construct($rows){$this->rows=$rows;}public function toArray(){return $this->rows;}};}
        public function find(){return $this->select()->toArray()[0]??null;}
        public function value($f){$q=clone $this;return ($q->field($f)->find()?:[])[$f]??null;}
        public function column($f){$q=clone $this;return array_column($q->field($f)->select()->toArray(),preg_replace('/^.*[.]/','',$f));}
        public function count(){$q=clone $this;return (int)$q->value('count(*)');}
        public function max($f){$q=clone $this;return $q->value('max('.$f.')');}
        public function update($row){$parts=[];foreach($row as $k=>$v)$parts[]=$k.'='.($v===null?'NULL':\think\facade\Db::$pdo->quote((string)$v));return \think\facade\Db::$pdo->exec('UPDATE '.$this->from.' SET '.implode(',',$parts).$this->suffix());}
        public function insert($row){$p=\think\facade\Db::$pdo;return $p->exec('INSERT INTO '.$this->from.' ('.implode(',',array_keys($row)).') VALUES ('.implode(',',array_map([$p,'quote'],array_map('strval',array_values($row)))).')');}
        public function insertGetId($row){$this->insert($row);return (int)\think\facade\Db::$pdo->lastInsertId();}
    }
}

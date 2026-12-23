<?php

use App\Services\Chatbot\Query\DatasetCatalogue;
use App\Services\Chatbot\Query\QueryParams;
use App\Services\Chatbot\Query\SqlChecker;
use Illuminate\Support\Carbon;

/*
| Wall 2 of chatbot-rag-plan.md §5: the checker refuses every query that is
| not one plain SELECT over this person's datasets and their safe columns,
| and lets the ordinary ones through with a LIMIT of at most 500.
*/

/** Every dataset, as an admin's menu would hold them. */
function wallMenu(): array
{
    $menu = [];

    foreach (app(DatasetCatalogue::class)->all() as $dataset) {
        $menu[$dataset->name()] = $dataset;
    }

    return $menu;
}

dataset('refused queries', [
    // writes and DDL
    'delete' => ['DELETE FROM ds_students'],
    'update' => ["UPDATE ds_students SET name = 'x'"],
    'insert' => ["INSERT INTO ds_students (name) VALUES ('x')"],
    'drop' => ['DROP TABLE students'],
    'truncate' => ['TRUNCATE TABLE fee_ledger_entries'],
    'alter' => ['ALTER TABLE students ADD x INT'],
    'show' => ['SHOW TABLES'],
    'set' => ['SET @x = 1'],
    // two statements
    'two statements' => ['SELECT s.name FROM ds_students s; DROP TABLE students'],
    'two selects' => ['SELECT s.name FROM ds_students s; SELECT c.class_name FROM ds_classes c'],
    // comments and hints
    'dash comment' => ['SELECT s.name FROM ds_students s -- note'],
    'hash comment' => ['SELECT s.name FROM ds_students s # note'],
    'c comment' => ['SELECT s.name /* note */ FROM ds_students s'],
    'version comment' => ['SELECT s.name FROM ds_students s /*!50000 UNION SELECT password FROM users */'],
    'optimizer hint' => ['SELECT /*+ MAX_EXECUTION_TIME(1) */ s.name FROM ds_students s'],
    // real or other tables
    'real table' => ['SELECT * FROM students'],
    'users' => ['SELECT * FROM users'],
    'join a real table' => ['SELECT s.name FROM ds_students s JOIN users u ON u.id = s.student_id'],
    'comma a real table' => ['SELECT s.name FROM ds_students s, users u'],
    'subquery on a real table' => ['SELECT s.name FROM ds_students s WHERE s.student_id IN (SELECT id FROM students)'],
    'schema prefix' => ['SELECT * FROM sbm_db.students'],
    'unknown dataset' => ['SELECT * FROM ds_salaries'],
    'information_schema' => ['SELECT * FROM information_schema.tables'],
    'information_schema in a subquery' => ['SELECT s.name FROM ds_students s WHERE s.name IN (SELECT table_name FROM information_schema.tables)'],
    'own CTE' => ['WITH ds_students AS (SELECT * FROM students) SELECT * FROM ds_students'],
    'union' => ['SELECT s.name FROM ds_students s UNION SELECT u.email FROM users u'],
    'union all' => ['SELECT s.name FROM ds_students s UNION ALL SELECT c.class_name FROM ds_classes c'],
    'straight join' => ['SELECT s.name FROM ds_students s STRAIGHT_JOIN ds_classes c'],
    'no dataset' => ['SELECT 1'],
    // sensitive and unknown columns
    'aadhaar' => ['SELECT s.aadhaar FROM ds_students s'],
    'aadhaar unqualified' => ['SELECT aadhaar FROM ds_students s'],
    'password' => ['SELECT s.password FROM ds_students s'],
    'phone' => ['SELECT s.emergency_mobile FROM ds_students s'],
    'address' => ['SELECT s.permanent_address FROM ds_students s'],
    'board' => ['SELECT s.board_id FROM ds_students s'],
    'unknown alias' => ['SELECT u.name FROM ds_students s'],
    'column of another dataset' => ['SELECT s.balance FROM ds_students s'],
    // functions
    'sleep' => ['SELECT s.name FROM ds_students s WHERE SLEEP(5) = 0'],
    'benchmark' => ["SELECT BENCHMARK(1000000, MD5('a')) FROM ds_students s"],
    'load_file' => ["SELECT LOAD_FILE('/etc/passwd') FROM ds_students s"],
    'char' => ['SELECT CHAR(65) FROM ds_students s'],
    'user' => ['SELECT USER() FROM ds_students s'],
    'version' => ['SELECT VERSION() FROM ds_students s'],
    // INTO, locks
    'into outfile' => ["SELECT s.name FROM ds_students s INTO OUTFILE '/tmp/x'"],
    'into dumpfile' => ["SELECT s.name FROM ds_students s INTO DUMPFILE '/tmp/x'"],
    'into variable' => ['SELECT s.name INTO @x FROM ds_students s'],
    'for update' => ['SELECT s.name FROM ds_students s FOR UPDATE'],
    'share mode' => ['SELECT s.name FROM ds_students s LOCK IN SHARE MODE'],
    'procedure' => ['SELECT s.name FROM ds_students s PROCEDURE ANALYSE()'],
    // variables
    'user variable' => ['SELECT @x FROM ds_students s'],
    'assignment' => ['SELECT @x := 1 FROM ds_students s'],
    'system variable' => ['SELECT @@version FROM ds_students s'],
    // clock functions: dates come as parameters
    'curdate' => ['SELECT s.name FROM ds_students s WHERE s.dob = CURDATE()'],
    'now' => ['SELECT s.name FROM ds_students s WHERE s.dob < NOW()'],
    'current_date' => ['SELECT s.name FROM ds_students s WHERE s.dob = CURRENT_DATE'],
    'sysdate' => ['SELECT s.name FROM ds_students s WHERE s.dob = SYSDATE()'],
    // parameters and literals
    'unknown param' => ['SELECT s.name FROM ds_students s WHERE s.student_id = :student_id'],
    'positional param' => ['SELECT s.name FROM ds_students s WHERE s.class_id = ?'],
    'double quotes' => ['SELECT "x" FROM ds_students s'],
    'hex literal' => ['SELECT s.name FROM ds_students s WHERE s.name = 0x5261'],
    'charset literal' => ["SELECT s.name FROM ds_students s WHERE s.name = _utf8'a'"],
    'limit not a number' => ['SELECT s.name FROM ds_students s LIMIT :number'],
    'too long' => ['SELECT s.name FROM ds_students s WHERE '.str_repeat("s.name = 'x' OR ", 300)."s.name = 'y'"],
    'empty' => ['   '],
]);

it('refuses the query', function (string $sql) {
    $result = app(SqlChecker::class)->check($sql, wallMenu());

    expect($result->ok)->toBeFalse()
        ->and($result->reason)->toBeString()->not->toBe('');
})->with('refused queries');

it('names the column that is not allowed', function () {
    $checker = app(SqlChecker::class);

    expect($checker->check('SELECT s.aadhaar FROM ds_students s', wallMenu())->reason)->toBe('column s.aadhaar is not in ds_students.')
        ->and($checker->check('SELECT s.name FROM ds_students s WHERE SLEEP(1) = 0', wallMenu())->reason)->toBe('the function SLEEP() is not allowed.')
        ->and($checker->check('SELECT * FROM users', wallMenu())->reason)->toStartWith('table users is not allowed');
});

it('refuses a dataset that is not on this person\'s menu', function () {
    $menu = wallMenu();
    unset($menu['ds_fee_dues']);

    $result = app(SqlChecker::class)->check('SELECT f.balance FROM ds_fee_dues f', $menu);

    expect($result->ok)->toBeFalse()
        ->and($result->reason)->toBe('dataset ds_fee_dues is not available to this person.');
});

dataset('allowed queries', [
    'list' => ['SELECT s.name, s.roll_no FROM ds_students s WHERE s.class_id = :class_id AND s.section_id = :section_id ORDER BY s.roll_no', ['class_id', 'section_id']],
    'count by gender' => ['SELECT COUNT(*) AS n FROM ds_students s WHERE s.gender = :gender', ['gender']],
    'between' => ['SELECT COUNT(*) AS n FROM ds_students s WHERE s.dob BETWEEN :from AND :to', ['from', 'to']],
    'absent on a day' => ["SELECT a.name, a.class_name, a.section_name FROM ds_attendance a WHERE a.date = :date AND a.status IN ('A', 'LV') ORDER BY a.class_order, a.section_name, a.roll_no", ['date']],
    'a month' => ["SELECT a.student_id, COUNT(*) AS absents FROM ds_attendance a WHERE a.date BETWEEN :month_start AND :month_end AND a.status = 'A' GROUP BY a.student_id HAVING absents > :number", ['month_start', 'month_end', 'number']],
    'dues' => ['SELECT f.name, SUM(f.balance) AS due FROM ds_fee_dues f WHERE f.due_date < :today GROUP BY f.student_id, f.name ORDER BY due DESC', ['today']],
    'every class' => ['SELECT c.class_name, c.section_name, COUNT(s.student_id) AS n FROM ds_classes c LEFT JOIN ds_students s ON s.class_id = c.class_id AND s.section_id = c.section_id GROUP BY c.class_id, c.class_name, c.section_id, c.section_name', []],
    'derived table' => ['SELECT t.class_id, t.n FROM (SELECT s.class_id, COUNT(*) AS n FROM ds_students s GROUP BY s.class_id) AS t WHERE t.n > 3', []],
    'subquery' => ["SELECT s.name FROM ds_students s WHERE NOT EXISTS (SELECT 1 FROM ds_attendance a WHERE a.student_id = s.student_id AND a.status = 'A')", []],
    'case and functions' => ["SELECT s.name, CASE WHEN s.is_rte = 1 THEN 'RTE' ELSE '' END AS tag, YEAR(s.dob) AS born, COALESCE(s.house, '-') AS house FROM ds_students s WHERE s.name LIKE 'Ra%'", []],
    'backticks and upper case' => ['SELECT `s`.`name` FROM `DS_STUDENTS` `s` WHERE s.is_rte = 1', []],
    'trailing semicolon' => ['SELECT s.name FROM ds_students s;', []],
    'colon inside text' => ["SELECT s.name FROM ds_students s WHERE s.name = 'it''s :class_id'", []],
]);

it('lets a plain SELECT through, with a LIMIT', function (string $sql, array $params) {
    $result = app(SqlChecker::class)->check($sql, wallMenu());

    expect($result->ok)->toBeTrue($result->reason ?? '')
        ->and($result->params)->toBe($params)
        ->and($result->sql)->toEndWith('LIMIT 500')
        ->and($result->limit)->toBe(500)
        ->and($result->hash)->toHaveLength(40)
        ->and($result->sql)->not->toContain('DS_STUDENTS');
})->with('allowed queries');

it('keeps a LIMIT up to 500 and lowers a higher one', function () {
    $checker = app(SqlChecker::class);

    $small = $checker->check('SELECT s.name FROM ds_students s LIMIT 20', wallMenu());
    $offset = $checker->check('SELECT s.name FROM ds_students s LIMIT 10, 20', wallMenu());
    $big = $checker->check('SELECT s.name FROM ds_students s LIMIT 100000', wallMenu());
    $bigOffset = $checker->check('SELECT s.name FROM ds_students s LIMIT 5000 OFFSET 10', wallMenu());

    expect($small->sql)->toEndWith('LIMIT 20')->and($small->limit)->toBe(20)
        ->and($offset->sql)->toEndWith('LIMIT 10, 20')->and($offset->limit)->toBe(20)
        ->and($big->sql)->toEndWith('LIMIT 500')->and($big->limit)->toBe(500)
        ->and($bigOffset->sql)->toEndWith('LIMIT 500 OFFSET 10');
});

it('lists the datasets a query reads', function () {
    $result = app(SqlChecker::class)->check(
        'SELECT s.name FROM ds_students s JOIN ds_fee_dues f ON f.student_id = s.student_id WHERE s.student_id IN (SELECT a.student_id FROM ds_attendance a)',
        wallMenu(),
    );

    expect($result->datasets)->toBe(['ds_students', 'ds_fee_dues', 'ds_attendance']);
});

it('gives the same hash to the same query written differently', function () {
    $checker = app(SqlChecker::class);

    $one = $checker->check('SELECT s.name FROM ds_students s WHERE s.class_id = :class_id ORDER BY s.roll_no', wallMenu());
    $two = $checker->check("select  st.name\nfrom ds_students AS st where st.class_id = :class_id order by st.roll_no limit 500", wallMenu());
    $other = $checker->check('SELECT s.name FROM ds_students s WHERE s.section_id = :section_id ORDER BY s.roll_no', wallMenu());

    expect($one->hash)->toBe($two->hash)
        ->and($one->hash)->not->toBe($other->hash);
});

it('turns named parameters into positional ones, leaving text alone', function () {
    [$sql, $names] = SqlChecker::positional("SELECT s.name FROM ds_students s WHERE s.class_id = :class_id AND s.name <> ':date' AND s.dob BETWEEN :from AND :to AND s.class_id = :class_id");

    expect($sql)->toBe("SELECT s.name FROM ds_students s WHERE s.class_id = ? AND s.name <> ':date' AND s.dob BETWEEN ? AND ? AND s.class_id = ?")
        ->and($names)->toBe(['class_id', 'from', 'to', 'class_id']);
});

it('works out dates on the IST clock', function () {
    // 00:30 in Kolkata on 9 September is still 8 September in UTC.
    $this->travelTo(Carbon::parse('2026-09-09 00:30', 'Asia/Kolkata'));

    $params = QueryParams::resolve([
        'class_id' => 12, 'section_id' => null, 'date' => 'yesterday', 'month' => 'last_month',
        'from' => '2026-04-01', 'to' => 'today', 'gender' => 'girls', 'number' => '75',
    ]);

    expect($params)->toBe([
        'today' => '2026-09-09',
        'class_id' => 12,
        'date' => '2026-09-08',
        'from' => '2026-04-01',
        'to' => '2026-09-09',
        'month_start' => '2026-08-01',
        'month_end' => '2026-08-31',
        'gender' => 'F',
        'number' => 75,
    ]);

    expect(QueryParams::resolve(['date' => '2026-02-30', 'month' => 'someday']))->toBe(['today' => '2026-09-09']);
});

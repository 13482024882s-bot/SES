<?php

use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->staffId = User::query()->where('username', 'staff')->value('id');
    $this->studentId = Student::query()->where('student_no', '2025-001')->value('student_id');
    $this->sectionId = Section::query()->where('section_code', 'BA101-A')->value('section_id');
    $this->cashId = PaymentMethod::query()->where('method_name', 'Cash')->value('payment_method_id');
});

/**
 * The procedures commit their own transactions, which also ends the transaction RefreshDatabase
 * uses for cleanup, so the next test must migrate a clean test database.
 */
function callProcedure(string $sql, array $bindings): void
{
    RefreshDatabaseState::$migrated = false;

    DB::statement($sql, $bindings);
}

test('functions return remaining slots, total units, and total paid', function () {
    expect((int) DB::scalar('SELECT fn_available_slots(?)', [$this->sectionId]))->toBe(28)
        ->and((float) DB::scalar('SELECT fn_total_units(?, ?, ?)', [$this->studentId, '2025-2026', '1st']))->toBe(6.0)
        ->and((float) DB::scalar('SELECT fn_total_paid(?, ?, ?)', [$this->studentId, '2025-2026', '1st']))->toBe(1500.0)
        ->and((float) DB::scalar('SELECT fn_total_paid(?, ?, ?)', [$this->studentId, '2025-2026', '2nd']))->toBe(0.0);
});

test('procedures enroll, drop, and reactivate a student', function () {
    callProcedure('CALL sp_enroll_student(?, ?, ?)', [$this->studentId, $this->sectionId, $this->staffId]);
    $enrollment = Enrollment::query()->where('student_id', $this->studentId)->where('section_id', $this->sectionId)->sole();
    expect($enrollment)->status->toBe('Enrolled')->processed_by->toBe($this->staffId);

    callProcedure('CALL sp_drop_enrollment(?, ?)', [$enrollment->enrollment_id, $this->staffId]);
    expect($enrollment->fresh()->status)->toBe('Dropped');

    callProcedure('CALL sp_enroll_student(?, ?, ?)', [$this->studentId, $this->sectionId, $this->staffId]);
    expect($enrollment->fresh()->status)->toBe('Enrolled');
});

test('the enrollment procedure refuses a full section without saving a record', function () {
    Section::query()->whereKey($this->sectionId)->update(['max_capacity' => 2]);

    expect(fn () => callProcedure('CALL sp_enroll_student(?, ?, ?)', [$this->studentId, $this->sectionId, $this->staffId]))
        ->toThrow(QueryException::class, 'The selected section is full.');

    $this->assertDatabaseMissing('enrollments', ['student_id' => $this->studentId, 'section_id' => $this->sectionId]);
});

test('the payment procedure records an eligible payment and refuses a term without enrollment', function () {
    $count = Payment::query()->count();

    callProcedure('CALL sp_record_payment(?, ?, ?, ?, ?, ?)', [$this->studentId, '2025-2026', '1st', '250.00', $this->cashId, $this->staffId]);
    expect(Payment::query()->count())->toBe($count + 1);

    expect(fn () => callProcedure('CALL sp_record_payment(?, ?, ?, ?, ?, ?)', [$this->studentId, '2025-2026', '2nd', '250.00', $this->cashId, $this->staffId]))
        ->toThrow(QueryException::class, 'Payment requires an active enrollment for the selected term.');
    expect(Payment::query()->count())->toBe($count + 1);
});

test('enrollment triggers refuse inactive students and full sections', function () {
    $enrollment = ['student_id' => $this->studentId, 'section_id' => $this->sectionId, 'status' => 'Enrolled'];

    Student::query()->whereKey($this->studentId)->update(['status' => 'Inactive']);
    expect(fn () => DB::table('enrollments')->insert($enrollment))
        ->toThrow(QueryException::class, 'Only active students may enroll.');

    Student::query()->whereKey($this->studentId)->update(['status' => 'Active']);
    DB::table('enrollments')->insert([...$enrollment, 'status' => 'Dropped']);
    Section::query()->whereKey($this->sectionId)->update(['max_capacity' => 2]);
    expect(fn () => DB::table('enrollments')->where('student_id', $this->studentId)->where('section_id', $this->sectionId)->update(['status' => 'Enrolled']))
        ->toThrow(QueryException::class, 'The selected section is full or unavailable.');
});

test('the section trigger refuses a capacity below current enrollment', function () {
    expect(fn () => DB::table('sections')->where('section_id', $this->sectionId)->update(['max_capacity' => 1]))
        ->toThrow(QueryException::class, 'Capacity cannot be lower than current enrollment.');
});

test('the payment trigger refuses an unavailable method', function () {
    PaymentMethod::query()->whereKey($this->cashId)->update(['method_available' => false]);

    expect(fn () => DB::table('payments')->insert([
        'student_id' => $this->studentId, 'school_year' => '2025-2026', 'semester' => '1st',
        'amount' => 100, 'payment_method_id' => $this->cashId,
    ]))->toThrow(QueryException::class, 'The payment method is unavailable.');
});

test('payment triggers keep payments append-only', function () {
    expect(fn () => DB::table('payments')->where('student_id', $this->studentId)->update(['amount' => 1]))
        ->toThrow(QueryException::class, 'Payment records are append-only.');
    expect(fn () => DB::table('payments')->where('student_id', $this->studentId)->delete())
        ->toThrow(QueryException::class, 'Payment records are append-only.');
});

test('check constraints refuse invalid values', function (string $table, array $values, string $constraint) {
    expect(fn () => DB::table($table)->limit(1)->update($values))->toThrow(QueryException::class, $constraint);
})->with([
    'units' => ['subjects', ['units' => 0], 'chk_subjects_units'],
    'year level' => ['students', ['year_level' => 6], 'chk_students_year'],
    'schedule' => ['sections', ['start_time' => '10:00', 'end_time' => '09:00'], 'chk_sections_time'],
]);

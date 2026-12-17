<?php

use App\Models\Enrollment;
use App\Models\PaymentMethod;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\EnrollmentService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->admin = User::query()->where('username', 'admin')->firstOrFail();
    $this->actingAs($this->admin);
});

function sectionPayload(array $overrides = []): array
{
    return [
        'section_code' => 'IT101-A',
        'subject_id' => Subject::query()->where('subject_code', 'IT101')->value('subject_id'),
        'school_year' => '2025-2026',
        'semester' => '1st',
        'max_capacity' => 40,
        ...$overrides,
    ];
}

test('a section code can be used only once per term', function () {
    $this->post(route('sections.store'), sectionPayload())->assertSessionHasErrors('section_code');
    $this->post(route('sections.store'), sectionPayload(['semester' => '2nd']))->assertSessionHasNoErrors();

    expect(Section::query()->where('section_code', 'IT101-A')->count())->toBe(2);
});

test('a section can be saved again with its own code and the schedule shown in the edit form', function () {
    $section = Section::query()->where('section_code', 'IT101-A')->firstOrFail();

    $this->get(route('sections.edit', $section->section_id))
        ->assertOk()
        ->assertSee('value="08:00"', false)
        ->assertSee('value="09:00"', false);

    $this->put(route('sections.update', $section->section_id), sectionPayload([
        'start_time' => '08:00', 'end_time' => '09:00', 'room' => 'LAB-9',
    ]))->assertSessionHasNoErrors();

    expect($section->fresh()->room)->toBe('LAB-9');
});

test('the edit form keeps an unavailable payment method unavailable', function () {
    $method = PaymentMethod::query()->create(['method_name' => 'Cheque', 'method_available' => false]);

    $this->get(route('payment-methods.edit', $method->payment_method_id))
        ->assertOk()
        ->assertSeeHtml('<option value="0" selected>');
});

test('detail pages show every stored field', function () {
    $student = Student::query()->where('student_no', '2025-001')->firstOrFail();
    $section = Section::query()->where('section_code', 'IT101-A')->firstOrFail();

    $this->get(route('students.show', $student->student_id))
        ->assertSeeInOrder(['Gender', 'Female', 'Email', 'jamie.santos@example.test', 'Contact number', '09171234567', 'Program', 'BSIT', 'Date registered']);
    $this->get(route('sections.show', $section->section_id))
        ->assertSeeInOrder(['Schedule days', 'MWF', 'Start time', '08:00', 'End time', '09:00', 'Room', 'LAB-1']);
});

test('a completed enrollment is not reactivated', function () {
    $enrollment = Enrollment::query()->firstOrFail();
    $enrollment->update(['status' => 'Completed']);

    expect(fn () => app(EnrollmentService::class)->enroll($enrollment->student_id, $enrollment->section_id, $this->admin->id))
        ->toThrow(ValidationException::class);
    expect($enrollment->fresh()->status)->toBe('Completed');
});

test('a dropped enrollment is reactivated', function () {
    $enrollment = Enrollment::query()->firstOrFail();
    $enrollment->update(['status' => 'Dropped']);

    app(EnrollmentService::class)->enroll($enrollment->student_id, $enrollment->section_id, $this->admin->id);

    expect($enrollment->fresh()->status)->toBe('Enrolled');
});

test('each report shows rows from its reporting view', function (string $type, array $expected) {
    $this->get(route('reports.index', ['type' => $type]))->assertOk()->assertSeeInOrder($expected);
})->with([
    'students' => ['students', ['2025-001', 'Jamie Santos', 'BSIT', 'jamie.santos@example.test']],
    'enrollments' => ['enrollments', ['Enrollment Report', 'Jamie Santos', 'IT101-A']],
    'sections' => ['sections', ['BA101-A', 'BA101', 'Morgan Cruz', '30', '28']],
    'payments' => ['payments', ['Payment Report', 'Jamie Santos', '1500.00', 'Cash']],
    'term summary' => ['term-summary', ['2025-001', 'Jamie Santos', '2025-2026', '1st', '2', '6.0', '1500.00']],
    'accounts' => ['accounts', ['admin@ses.example.test', 'staff@ses.example.test']],
]);

test('report filters narrow the rows and reject values outside the allowed list', function () {
    Student::query()->where('student_no', '2025-002')->update(['status' => 'Graduated']);

    $this->get(route('reports.index', ['type' => 'students', 'status' => 'Graduated']))
        ->assertSee('2025-002')->assertDontSee('2025-001');
    $this->get(route('reports.index', ['type' => 'payments', 'semester' => '2nd']))
        ->assertSee('No records match the selected filters.');
    $this->get(route('reports.index', ['status' => 'Unknown']))->assertSessionHasErrors('status');
});

test('only administrators can open or export the account report', function (string $username) {
    $this->actingAs(User::query()->where('username', $username)->firstOrFail());

    $this->get(route('reports.index', ['type' => 'accounts']))->assertForbidden();
    $this->get(route('reports.export', ['type' => 'accounts']))->assertForbidden();
    $this->get(route('reports.index'))->assertOk()->assertDontSee('value="accounts"', false);
})->with(['staff', 'viewer']);

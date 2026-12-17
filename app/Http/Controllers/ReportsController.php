<?php

namespace App\Http\Controllers;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportsController extends Controller
{
    private const TYPES = [
        'students' => 'Students',
        'enrollments' => 'Enrollments',
        'sections' => 'Section availability',
        'payments' => 'Payments',
        'term-summary' => 'Student term summary',
        'accounts' => 'User accounts',
    ];

    private const STATUSES = ['Active', 'Inactive', 'Graduated', 'Enrolled', 'Dropped', 'Completed'];

    public function index(Request $request): View
    {
        $filters = $this->validatedFilters($request);
        [$title, $headers, $rows] = $this->reportData($filters);

        $types = $request->user()?->isAdmin() ? self::TYPES : Arr::except(self::TYPES, 'accounts');
        $statuses = self::STATUSES;

        return view('reports.index', compact('filters', 'title', 'headers', 'rows', 'types', 'statuses'));
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->validatedFilters($request);
        [$title, $headers, $rows] = $this->reportData($filters);

        return response()->streamDownload(function () use ($headers, $rows): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, $headers);

            foreach ($rows as $row) {
                fputcsv($output, array_map($this->spreadsheetSafe(...), $row));
            }

            fclose($output);
        }, Str::slug($title).'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function validatedFilters(Request $request): array
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(array_keys(self::TYPES))],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'school_year' => ['nullable', 'string', 'size:9'],
            'semester' => ['nullable', Rule::in(['1st', '2nd', 'Summer'])],
        ]);
        $filters['type'] ??= 'students';

        abort_if($filters['type'] === 'accounts' && ! $request->user()?->isAdmin(), 403);

        return $filters;
    }

    /**
     * Build a report from its database reporting view.
     *
     * @return array{0: string, 1: list<string>, 2: list<list<mixed>>}
     */
    private function reportData(array $filters): array
    {
        return match ($filters['type']) {
            'enrollments' => [
                'Enrollment Report',
                ['Student no.', 'Student', 'Section', 'Subject', 'School year', 'Semester', 'Status', 'Enrolled at'],
                $this->rows(
                    $this->filtered('v_enrollment_details', $filters, ['status', 'school_year', 'semester'])->orderByDesc('enrollment_datetime'),
                    fn (stdClass $row): array => [$row->student_no, $row->student_name, $row->section_code, $row->subject_code, $row->school_year, $row->semester, $row->status, $row->enrollment_datetime],
                ),
            ],
            'sections' => [
                'Section Availability Report',
                ['Section', 'Subject', 'Instructor', 'School year', 'Semester', 'Enrolled', 'Capacity', 'Available slots'],
                $this->rows(
                    $this->filtered('v_section_availability', $filters, ['school_year', 'semester'])->orderBy('school_year')->orderBy('section_code'),
                    fn (stdClass $row): array => [$row->section_code, $row->subject_code, $row->instructor, $row->school_year, $row->semester, $row->enrolled_count, $row->max_capacity, max(0, $row->available_slots)],
                ),
            ],
            'payments' => [
                'Payment Report',
                ['Student no.', 'Student', 'School year', 'Semester', 'Amount', 'Payment method', 'Paid at'],
                $this->rows(
                    $this->filtered('v_payment_history', $filters, ['school_year', 'semester'])->orderByDesc('payment_datetime'),
                    fn (stdClass $row): array => [$row->student_no, $row->student_name, $row->school_year, $row->semester, number_format((float) $row->amount, 2, '.', ''), $row->method_name, $row->payment_datetime],
                ),
            ],
            'term-summary' => [
                'Student Term Summary Report',
                ['Student no.', 'Student', 'School year', 'Semester', 'Subjects', 'Total units', 'Total paid'],
                $this->rows(
                    $this->filtered('v_student_term_summary', $filters, ['school_year', 'semester'])->orderBy('school_year')->orderBy('semester')->orderBy('student_no'),
                    fn (stdClass $row): array => [$row->student_no, $row->student_name, $row->school_year, $row->semester, $row->subjects_enrolled, number_format((float) $row->total_units, 1, '.', ''), number_format((float) $row->total_paid, 2, '.', '')],
                ),
            ],
            'accounts' => [
                'User Account Report',
                ['Username', 'First name', 'Last name', 'Email', 'Role', 'Status', 'Last used'],
                $this->rows(
                    $this->filtered('v_user_accounts', $filters, ['status'])->orderBy('username'),
                    fn (stdClass $row): array => [$row->username, $row->first_name, $row->last_name, $row->email, $row->role, $row->status, $row->last_login],
                ),
            ],
            default => [
                'Student Report',
                ['Student no.', 'Name', 'Program', 'Year', 'Status', 'Email'],
                $this->rows(
                    $this->filtered('v_student_details', $filters, ['status'])->orderBy('student_no'),
                    fn (stdClass $row): array => [$row->student_no, $row->full_name, $row->program_code, $row->year_level, $row->status, $row->email],
                ),
            ],
        };
    }

    /**
     * @param  list<string>  $columns
     */
    private function filtered(string $view, array $filters, array $columns): Builder
    {
        $query = DB::table($view);

        foreach ($columns as $column) {
            if (($filters[$column] ?? null) !== null) {
                $query->where($column, $filters[$column]);
            }
        }

        return $query;
    }

    /**
     * @param  Closure(stdClass): list<mixed>  $columns
     * @return list<list<mixed>>
     */
    private function rows(Builder $query, Closure $columns): array
    {
        return array_values($query->get()
            ->map(fn (stdClass $row): array => array_map(fn (mixed $value): mixed => $value ?? '', $columns($row)))
            ->all());
    }

    private function spreadsheetSafe(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^[\s]*[=+\-@]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }
}

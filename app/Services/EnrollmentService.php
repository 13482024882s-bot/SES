<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Section;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EnrollmentService
{
    public function enroll(int $studentId, int $sectionId, int $userId): Enrollment
    {
        return DB::transaction(function () use ($studentId, $sectionId, $userId): Enrollment {
            $student = Student::query()->lockForUpdate()->findOrFail($studentId);
            $section = Section::query()->lockForUpdate()->findOrFail($sectionId);

            if ($student->status !== 'Active') {
                throw ValidationException::withMessages(['student_id' => 'Only active students may enroll.']);
            }

            $existing = Enrollment::query()
                ->where('student_id', $studentId)
                ->where('section_id', $sectionId)
                ->lockForUpdate()
                ->first();

            if ($existing?->status === 'Enrolled') {
                throw ValidationException::withMessages(['section_id' => 'This student is already enrolled in the section.']);
            }

            if ($existing?->status === 'Completed') {
                throw ValidationException::withMessages(['section_id' => 'This student has already completed the section.']);
            }

            $enrolled = $section->enrollments()->where('status', 'Enrolled')->count();

            if ($enrolled >= $section->max_capacity) {
                throw ValidationException::withMessages(['section_id' => 'The selected section is full.']);
            }

            if ($existing !== null) {
                $existing->update([
                    'status' => 'Enrolled',
                    'enrollment_datetime' => now(),
                    'processed_by' => $userId,
                ]);

                return $existing->refresh();
            }

            return Enrollment::query()->create([
                'student_id' => $studentId,
                'section_id' => $sectionId,
                'status' => 'Enrolled',
                'processed_by' => $userId,
            ]);
        }, attempts: 3);
    }

    public function drop(int $enrollmentId, int $userId): Enrollment
    {
        $enrollmentReference = Enrollment::query()
            ->select(['enrollment_id', 'student_id', 'section_id'])
            ->findOrFail($enrollmentId);

        return DB::transaction(function () use ($enrollmentReference, $userId): Enrollment {
            Student::query()->lockForUpdate()->findOrFail($enrollmentReference->student_id);
            Section::query()->lockForUpdate()->findOrFail($enrollmentReference->section_id);
            $enrollment = Enrollment::query()->lockForUpdate()->findOrFail($enrollmentReference->enrollment_id);

            if ($enrollment->status !== 'Enrolled') {
                throw ValidationException::withMessages(['enrollment_id' => 'Only an active enrollment can be dropped.']);
            }

            $enrollment->update([
                'status' => 'Dropped',
                'processed_by' => $userId,
            ]);

            return $enrollment->refresh();
        }, attempts: 3);
    }
}

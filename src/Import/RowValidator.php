<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\ParsedRow;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Role;
use EnrolmentSync\Domain\Status;

final class RowValidator
{
    /**
     * @param array<string, string> $rawRow
     * @return ParsedRow|array{reason: Reason, message: string}
     */
    public function validate(int $line, array $rawRow): ParsedRow|array
    {
        $email = Normalizer::normalizeEmail($rawRow['email'] ?? '');
        $firstName = Normalizer::normalizeDisplayName($rawRow['first_name'] ?? '');
        $lastName = Normalizer::normalizeDisplayName($rawRow['last_name'] ?? '');
        $courseCode = Normalizer::normalizeCourseCode($rawRow['course_code'] ?? '');
        $roleRaw = strtolower(trim($rawRow['role'] ?? ''));
        $startsRaw = trim($rawRow['starts_at'] ?? '');
        $endsRaw = trim($rawRow['ends_at'] ?? '');
        $statusRaw = strtolower(trim($rawRow['status'] ?? ''));
        $updatedRaw = trim($rawRow['source_updated_at'] ?? '');

        $required = [
            'email' => $email,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'course_code' => $courseCode,
            'role' => $roleRaw,
            'starts_at' => $startsRaw,
            'ends_at' => $endsRaw,
            'status' => $statusRaw,
            'source_updated_at' => $updatedRaw,
        ];

        $missingFields = [];
        foreach ($required as $field => $value) {
            if ($value === '') {
                $missingFields[] = $field;
            }
        }

        if ($missingFields !== []) {
            return [
                'reason' => Reason::MISSING_FIELD,
                'message' => sprintf('Missing required field(s): %s.', implode(', ', $missingFields)),
            ];
        }

        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return [
                'reason' => Reason::INVALID_EMAIL,
                'message' => sprintf('Invalid email address: "%s".', $rawRow['email'] ?? ''),
            ];
        }

        $role = Role::tryFrom($roleRaw);
        if ($role === null) {
            return [
                'reason' => Reason::MISSING_FIELD,
                'message' => sprintf(
                    'Invalid role "%s"; expected student, teacher, or assistant.',
                    $rawRow['role'] ?? ''
                ),
            ];
        }

        $status = Status::tryFrom($statusRaw);
        if ($status === null) {
            return [
                'reason' => Reason::MISSING_FIELD,
                'message' => sprintf(
                    'Invalid status "%s"; expected active or suspended.',
                    $rawRow['status'] ?? ''
                ),
            ];
        }

        $startsAt = Normalizer::parseInstitutionTimestamp($startsRaw);
        $endsAt = Normalizer::parseInstitutionTimestamp($endsRaw);
        $sourceUpdatedAt = Normalizer::parseInstitutionTimestamp($updatedRaw);

        if ($startsAt === null || $endsAt === null || $sourceUpdatedAt === null) {
            $badCols = [];
            if ($startsAt === null) {
                $badCols[] = 'starts_at';
            }
            if ($endsAt === null) {
                $badCols[] = 'ends_at';
            }
            if ($sourceUpdatedAt === null) {
                $badCols[] = 'source_updated_at';
            }

            return [
                'reason' => Reason::BAD_DATE,
                'message' => sprintf('Invalid ISO-8601 local timestamp in %s.', implode(', ', $badCols)),
            ];
        }

        if ($endsAt < $startsAt) {
            return [
                'reason' => Reason::ENDS_BEFORE_START,
                'message' => 'ends_at cannot be earlier than starts_at.',
            ];
        }

        return new ParsedRow(
            line: $line,
            email: $email,
            firstName: $firstName,
            lastName: $lastName,
            courseCode: $courseCode,
            role: $role,
            startsAt: $startsAt,
            endsAt: $endsAt,
            status: $status,
            sourceUpdatedAt: $sourceUpdatedAt,
        );
    }
}

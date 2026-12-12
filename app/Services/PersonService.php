<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Locale;
use App\Models\Person;
use App\Models\PersonName;
use App\Models\PersonRole;
use App\Models\PersonRoleType;
use App\Support\LocaleCode;
use App\Support\NameNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class PersonService
{
    public function createMinimalPerson(
        string $name,
        ?string $localeCode = null,
        ?string $canonicalNameAr = null,
        bool $isStub = true,
        ?int $rawRecordId = null,
        string $nameType = 'known',
        ?string $roleCode = null,
    ): Person {
        $trimmedName = trim($name);
        if ($trimmedName === '') {
            throw new InvalidArgumentException('Person name cannot be empty.');
        }

        return DB::transaction(function () use (
            $trimmedName,
            $localeCode,
            $canonicalNameAr,
            $isStub,
            $rawRecordId,
            $nameType,
            $roleCode,
        ): Person {
            $person = Person::query()->create([
                'public_id' => (string) Str::uuid(),
                'canonical_name_ar' => $canonicalNameAr !== null && trim($canonicalNameAr) !== '' ? trim($canonicalNameAr) : null,
                'display_name_fallback' => $trimmedName,
                'is_stub' => $isStub,
                'identity_state' => $isStub ? 'stub' : 'unverified',
                'raw_record_id' => $rawRecordId,
            ]);

            $this->addName(
                person: $person,
                name: $trimmedName,
                localeCode: $localeCode,
                nameType: $nameType,
                rawRecordId: $rawRecordId,
            );

            if ($roleCode !== null) {
                $this->assignRole(
                    person: $person,
                    roleCode: $roleCode,
                    rawRecordId: $rawRecordId,
                );
            }

            return $person->refresh();
        });
    }

    public function addName(
        Person $person,
        string $name,
        ?string $localeCode = null,
        string $nameType = 'known',
        ?int $citationId = null,
        ?int $rawRecordId = null,
    ): PersonName {
        $trimmed = trim($name);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Person name cannot be empty.');
        }

        $localeId = null;
        if ($localeCode !== null) {
            $normalizedCode = LocaleCode::normalize($localeCode);
            $locale = Locale::query()->where('code', $normalizedCode)->first();
            if (! $locale instanceof Locale) {
                throw new InvalidArgumentException("Unknown locale code: {$localeCode}");
            }
            $localeId = $locale->id;
        }

        return PersonName::query()->create([
            'person_id' => $person->id,
            'locale_id' => $localeId,
            'name' => $trimmed,
            'normalized_name' => NameNormalizer::normalize($trimmed),
            'name_type' => $nameType,
            'citation_id' => $citationId,
            'raw_record_id' => $rawRecordId,
        ]);
    }

    public function assignRole(
        Person $person,
        string $roleCode,
        ?int $citationId = null,
        ?int $rawRecordId = null,
        string $reviewState = 'draft',
    ): PersonRole {
        $roleType = PersonRoleType::query()->where('code', $roleCode)->first();
        if (! $roleType instanceof PersonRoleType) {
            throw new InvalidArgumentException("Unknown person role type: {$roleCode}");
        }

        $query = PersonRole::query()
            ->where('person_id', $person->id)
            ->where('role_type_id', $roleType->id);

        if ($citationId === null) {
            $query->whereNull('citation_id');
        } else {
            $query->where('citation_id', $citationId);
        }

        $existing = $query->first();
        if ($existing instanceof PersonRole) {
            return $existing;
        }

        return PersonRole::query()->create([
            'person_id' => $person->id,
            'role_type_id' => $roleType->id,
            'citation_id' => $citationId,
            'raw_record_id' => $rawRecordId,
            'review_state' => $reviewState,
        ]);
    }

    public function findByPublicId(string $publicId): ?Person
    {
        return Person::query()
            ->where('public_id', $publicId)
            ->with(['names', 'roles.roleType'])
            ->first();
    }
}

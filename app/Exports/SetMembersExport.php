<?php

namespace App\Exports;

use App\Models\ProfilePrivacy;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * What a set coordinator may take away about their own members. Name, email,
 * set, chapter and status are what the admin member list already shows them;
 * phone, place and profession are included only where the member has chosen to
 * share them. Pass a query already limited to the coordinator's sets.
 */
class SetMembersExport implements FromCollection, WithHeadings, WithMapping
{
    public function __construct(protected Builder $members) {}

    public function collection()
    {
        return $this->members
            ->with(['graduatingSet:id,name', 'chapter:id,name', 'profilePrivacy'])
            ->orderBy('graduating_set_id')
            ->orderBy('name')
            ->get();
    }

    public function headings(): array
    {
        return ['Name', 'Email', 'Set', 'Chapter', 'Status', 'Profile claimed', 'Phone', 'City', 'Country', 'Profession', 'Joined', 'Last seen'];
    }

    /** @param User $member */
    public function map($member): array
    {
        $privacy = $member->profilePrivacy ?? new ProfilePrivacy;

        return [
            $member->name,
            $member->email,
            $member->graduatingSet?->name,
            $member->chapter?->name,
            $member->status,
            $member->account_claimed ? 'Yes' : 'No',
            $privacy->show_phone ? $member->phone : null,
            $privacy->show_location ? $member->city : null,
            $privacy->show_location ? $member->country : null,
            $privacy->show_profession ? $member->profession : null,
            $member->created_at?->format('Y-m-d'),
            $member->last_seen_at?->format('Y-m-d'),
        ];
    }
}

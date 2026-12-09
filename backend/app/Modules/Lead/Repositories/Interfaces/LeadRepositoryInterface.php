<?php

namespace App\Modules\Lead\Repositories\Interfaces;

use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\User;
use App\Modules\Lead\DTOs\CreateLeadDTO;
use App\Modules\Lead\DTOs\ImportLeadDTO;
use App\Modules\Lead\DTOs\LeadFilterDTO;
use App\Modules\Lead\DTOs\UpdateLeadDTO;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface LeadRepositoryInterface
{
    public function paginate(int $companyId, int $userId, bool $viewAll, LeadFilterDTO $filter): LengthAwarePaginator;
    public function recipients(int $companyId, int $userId, bool $viewAll, LeadFilterDTO $filter): Collection;
    public function findById(int $id, int $companyId): ?Lead;
    public function findOpenForItem(int $contactId, int $companyId, ?int $listingId, ?int $exceptLeadId = null): ?Lead;
    public function findByContact(int $contactId, int $companyId, string $category = null): ?Lead;
    public function create(int $companyId, CreateLeadDTO $dto): Lead;
    public function update(Lead $lead, UpdateLeadDTO $dto): Lead;
    public function assign(Lead $lead, int $assignedTo, int $assignedBy): Lead;
    public function reassignBulk(int $companyId, int $fromUserId, int $toUserId, bool $includeClosed, ?int $room = null): array;
    public function delete(Lead $lead): void;
    public function deleteBulk(int $companyId, array $leadIds): int;
    public function logEvent(Lead $lead, string $event, array $payload): LeadEvent;
    public function findCounsellor(int $userId, int $companyId, bool $activeOnly = true): ?User;
    public function countActiveLeadsFor(int $userId): int;
    public function analytics(int $companyId, ?int $userId = null, bool $viewAll = true, ?int $staffId = null): array;
    public function logs(int $companyId, int $userId, bool $viewAll, array $filter): LengthAwarePaginator;
    public function pushCrmOutbox(Lead $lead, string $event): void;
    public function exportAll(int $companyId, LeadFilterDTO $filter): Collection;
    public function import(int $companyId, int $userId, ImportLeadDTO $dto): \App\Models\LeadImport;
}

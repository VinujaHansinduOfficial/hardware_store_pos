<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Auth;

class EnterprisePermissionsTest extends TestBase
{
    private array $origSession = [];

    protected function setUp(): void
    {
        $this->origSession = $_SESSION ?? [];
        $this->pdo()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->pdo()->inTransaction()) {
            $this->pdo()->rollBack();
        }
        $_SESSION = $this->origSession;
    }

    public function testCustomRoleDiscountCapAndBranchPinnedAccess(): void
    {
        $pdo = $this->pdo();

        // Create a custom role with 15% max POS discount
        $rName = 'Branch Supervisor ' . bin2hex(random_bytes(2));
        $pdo->prepare("INSERT INTO roles (name, description, max_discount_pct) VALUES (?, 'Site lead', 15.00)")
            ->execute([$rName]);
        $roleId = (int)$pdo->lastInsertId();

        // Create two branches
        $pdo->prepare("INSERT INTO branches (tenant_id, code, name, is_default, is_active) VALUES (1, ?, 'Branch North', 0, 1)")
            ->execute(['BR-N-' . bin2hex(random_bytes(2))]);
        $branchNorth = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO branches (tenant_id, code, name, is_default, is_active) VALUES (1, ?, 'Branch South', 0, 1)")
            ->execute(['BR-S-' . bin2hex(random_bytes(2))]);
        $branchSouth = (int)$pdo->lastInsertId();

        // Simulate logged-in Branch Supervisor pinned to Branch North
        $_SESSION['auth_user'] = [
            'id'                 => 99999,
            'tenant_id'          => 1,
            'role_id'            => $roleId,
            'role_name'          => $rName,
            'assigned_branch_id' => $branchNorth,
        ];
        unset($_SESSION['active_branch_id']);

        // 1. Custom role's 15% discount cap is enforced dynamically
        $this->assertEquals(15.0, Auth::maxDiscountPercent($pdo));

        // 2. Active branch resolves strictly to pinned branch
        $this->assertSame($branchNorth, Auth::activeBranchId($pdo));

        // 3. Attempting to switch to Branch South is blocked for pinned staff
        Auth::setActiveBranch($branchSouth);
        $this->assertSame($branchNorth, Auth::activeBranchId($pdo));

        // 4. Admin retains HQ multi-branch switching
        $_SESSION['auth_user']['role_name'] = 'Admin';
        Auth::setActiveBranch($branchSouth);
        $this->assertSame($branchSouth, Auth::activeBranchId($pdo));
        $this->assertEquals(100.0, Auth::maxDiscountPercent($pdo));
    }
}

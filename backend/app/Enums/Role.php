<?php

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';
    case TeamLead = 'team_lead';
    case Analyst = 'analyst';
    case ClientViewer = 'client_viewer';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::TeamLead => 'Team lead',
            self::Analyst => 'Analyst',
            self::ClientViewer => 'Client viewer',
        };
    }

    /** @return list<Permission> */
    public function permissions(): array
    {
        $all = Permission::cases();
        $without = fn (Permission ...$excluded) => array_values(array_filter(
            $all,
            fn (Permission $p) => ! in_array($p, $excluded, true),
        ));

        return match ($this) {
            self::Admin => $all,
            self::TeamLead => $without(Permission::SettingsClients, Permission::AlertsRules),
            self::Analyst => $without(
                Permission::SettingsUsers,
                Permission::SettingsClients,
                Permission::SettingsGoals,
                Permission::ReviewsApprove,
                Permission::AlertsRules,
                // Analysts prepare imports; a team lead or admin confirms them
                Permission::FeederConfirm,
                Permission::FeederCogs,
                Permission::FeederFees,
                Permission::FeederProducts,
            ),
            self::ClientViewer => [
                Permission::OverviewView,
                Permission::ReviewsView,
                Permission::SalesView,
                Permission::AdvertisingView,
                Permission::ProductsView,
                Permission::LaunchesView,
                Permission::OperationsView,
                Permission::ForecastView,
                Permission::AlertsView,
                Permission::AskView,
                // Targets and their performance, read-only (net profit stays hidden: no profit.view)
                Permission::TargetsView,
            ],
        };
    }

    public function can(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /** Agency staff (everyone except client viewers) can be assigned alerts and tasks. */
    public function isStaff(): bool
    {
        return $this !== self::ClientViewer;
    }
}

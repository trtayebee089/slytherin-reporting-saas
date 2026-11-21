<?php

namespace App\Enums;

/**
 * Permissions. The first block mirrors frontend/app/config/permissions.ts one to one, so the
 * UI and the API agree on what each role can see. The second block is server-only: actions the
 * UI exposes without a dedicated permission, which still must not be open to every role.
 */
enum Permission: string
{
    case OverviewView = 'overview.view';
    case ReviewsView = 'reviews.view';
    case ReviewsEdit = 'reviews.edit';
    case ReviewsApprove = 'reviews.approve';
    case SalesView = 'sales.view';
    case AdvertisingView = 'advertising.view';
    case ProductsView = 'products.view';
    case LaunchesView = 'launches.view';
    case OperationsView = 'operations.view';
    case ForecastView = 'forecast.view';
    case ProfitView = 'profit.view';
    case AlertsView = 'alerts.view';
    case AlertsManage = 'alerts.manage';
    // Alert rules are agency-wide: only roles that can see every client may change them
    case AlertsRules = 'alerts.rules';
    case AskView = 'ask.view';
    case WorkspaceView = 'workspace.view';
    case SettingsView = 'settings.view';
    case SettingsUsers = 'settings.users';
    case SettingsClients = 'settings.clients';
    case SettingsConnections = 'settings.connections';
    case SettingsGoals = 'settings.goals';
    // Data Feeder
    case FeederView = 'feeder.view';
    case FeederImport = 'feeder.import';
    case FeederConfirm = 'feeder.confirm';
    case FeederCogs = 'feeder.cogs';
    case FeederFees = 'feeder.fees';
    // Add and edit products, and confirm product catalog imports
    case FeederProducts = 'feeder.products';
    // Target Planner: see targets and performance; create, edit and copy targets
    case TargetsView = 'targets.view';
    case TargetsManage = 'targets.manage';

    // Server-only
    case ProductsNotes = 'products.notes';
    case TeamView = 'team.view';
}

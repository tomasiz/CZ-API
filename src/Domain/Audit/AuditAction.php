<?php

declare(strict_types=1);

namespace Casamiza\Domain\Audit;

/** Actions journalisées. Les valeurs sont des codes `snake_case` : le front les traduit. */
enum AuditAction: string
{
    // Connexions
    case LoginSucceeded = 'login_succeeded';
    case LoginFailed = 'login_failed';
    case Logout = 'logout';
    case RefreshReuseDetected = 'refresh_reuse_detected';
    case PasswordResetCompleted = 'password_reset_completed';
    case PasswordResetByCli = 'password_reset_by_cli';

    // Équipe
    case MemberInvited = 'member_invited';
    case InvitationResent = 'invitation_resent';
    case MemberActivated = 'member_activated';
    case MemberRoleChanged = 'member_role_changed';
    case MemberRemoved = 'member_removed';

    // Secrets et réglages
    case OwnerStripeKeySet = 'owner_stripe_key_set';
    case OwnerStripeKeyRemoved = 'owner_stripe_key_removed';
    case IntegrationSaved = 'integration_saved';
    case IntegrationRemoved = 'integration_removed';
    case CompanySettingsUpdated = 'company_settings_updated';
    case PropertyOwnerChanged = 'property_owner_changed';
    case PropertyDisplayNameChanged = 'property_display_name_changed';
    case BeyondFeesImported = 'beyond_fees_imported';
    case GuestyCostsImported = 'guesty_costs_imported';
    case GuestyCostInvoiceDeleted = 'guesty_cost_invoice_deleted';
    case ServiceCreated = 'service_created';
    case ServiceUpdated = 'service_updated';
    case ServiceDeleted = 'service_deleted';
    case ArrivalStepsImported = 'arrival_steps_imported';
    case ArrivalStepAdded = 'arrival_step_added';
    case ArrivalStepReplaced = 'arrival_step_replaced';
    case ArrivalStepRemoved = 'arrival_step_removed';
    case ArrivalStepsReordered = 'arrival_steps_reordered';
    case KnowledgeMediaImported = 'knowledge_media_imported';
    case KnowledgeCategoryCreated = 'knowledge_category_created';
    case KnowledgeCategoryUpdated = 'knowledge_category_updated';
    case KnowledgeCategoryDeleted = 'knowledge_category_deleted';
    case PropertyKnowledgeTextUpdated = 'property_knowledge_text_updated';
    case PropertyMediaAdded = 'property_media_added';
    case PropertyMediaRemoved = 'property_media_removed';
    case WebhookActivated = 'webhook_activated';
    case WebhookDeactivated = 'webhook_deactivated';
    case PaymentDomainRegistered = 'payment_domain_registered';
    case StockItemCreated = 'stock_item_created';
    case StockItemUpdated = 'stock_item_updated';
    case StockItemDeleted = 'stock_item_deleted';
    case StockAdjusted = 'stock_adjusted';

    // Factures
    case InvoiceCreated = 'invoice_created';
    case InvoicePaymentUpdated = 'invoice_payment_updated';
    case InvoiceEmailed = 'invoice_emailed';
    case InvoicesImported = 'invoices_imported';

    // Ventes additionnelles
    case SaleCancelled = 'sale_cancelled';
    case SaleRefunded = 'sale_refunded';

    public function family(): AuditFamily
    {
        return match ($this) {
            self::LoginSucceeded, self::LoginFailed, self::Logout, self::RefreshReuseDetected,
            self::PasswordResetCompleted, self::PasswordResetByCli => AuditFamily::Access,
            self::MemberInvited, self::InvitationResent, self::MemberActivated,
            self::MemberRoleChanged, self::MemberRemoved => AuditFamily::Team,
            self::OwnerStripeKeySet, self::OwnerStripeKeyRemoved, self::IntegrationSaved,
            self::IntegrationRemoved, self::CompanySettingsUpdated, self::PropertyOwnerChanged,
            self::PropertyDisplayNameChanged, self::BeyondFeesImported, self::GuestyCostsImported, self::GuestyCostInvoiceDeleted, self::ServiceCreated, self::ServiceUpdated, self::ServiceDeleted, self::ArrivalStepsImported, self::KnowledgeCategoryCreated, self::KnowledgeCategoryUpdated,
            self::ArrivalStepAdded, self::ArrivalStepReplaced, self::ArrivalStepRemoved, self::ArrivalStepsReordered,
            self::KnowledgeMediaImported, self::KnowledgeCategoryDeleted, self::PropertyKnowledgeTextUpdated, self::PropertyMediaAdded, self::PropertyMediaRemoved, self::WebhookActivated, self::WebhookDeactivated, self::PaymentDomainRegistered,
            self::StockItemCreated, self::StockItemUpdated, self::StockItemDeleted, self::StockAdjusted => AuditFamily::Settings,
            self::InvoiceCreated, self::InvoicePaymentUpdated, self::InvoiceEmailed,
            self::InvoicesImported => AuditFamily::Invoices,
            self::SaleCancelled, self::SaleRefunded => AuditFamily::Sales,
        };
    }
}

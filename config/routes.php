<?php

declare(strict_types=1);

use Casamiza\Domain\User\Role;
use Casamiza\Http\Controller\AuditLogController;
use Casamiza\Http\Controller\AuthController;
use Casamiza\Http\Controller\CompanyController;
use Casamiza\Http\Controller\CostController;
use Casamiza\Http\Controller\DashboardController;
use Casamiza\Http\Controller\ExtraController;
use Casamiza\Http\Controller\GuestArrivalStepController;
use Casamiza\Http\Controller\GuestBrandingController;
use Casamiza\Http\Controller\GuestGuideController;
use Casamiza\Http\Controller\GuestKnowledgeController;
use Casamiza\Http\Controller\GuestLinkController;
use Casamiza\Http\Controller\GuestMeController;
use Casamiza\Http\Controller\GuestOrderController;
use Casamiza\Http\Controller\GuestPhotoController;
use Casamiza\Http\Controller\GuestServicesController;
use Casamiza\Http\Controller\GuestSessionController;
use Casamiza\Http\Controller\GuestyCostController;
use Casamiza\Http\Controller\GuestySettingsController;
use Casamiza\Http\Controller\GuestyWebhookController;
use Casamiza\Http\Controller\HealthController;
use Casamiza\Http\Controller\IntegrationController;
use Casamiza\Http\Controller\InvoiceController;
use Casamiza\Http\Controller\KnowledgeCategoryController;
use Casamiza\Http\Controller\MeController;
use Casamiza\Http\Controller\OwnerController;
use Casamiza\Http\Controller\OwnerEmailController;
use Casamiza\Http\Controller\OwnerStatsController;
use Casamiza\Http\Controller\PropertyArrivalStepController;
use Casamiza\Http\Controller\PropertyController;
use Casamiza\Http\Controller\PropertyKnowledgeController;
use Casamiza\Http\Controller\ReservationController;
use Casamiza\Http\Controller\SaleController;
use Casamiza\Http\Controller\SearchController;
use Casamiza\Http\Controller\ServiceController;
use Casamiza\Http\Controller\StatementController;
use Casamiza\Http\Controller\StockItemController;
use Casamiza\Http\Controller\StripeSettingsController;
use Casamiza\Http\Controller\StripeWebhookController;
use Casamiza\Http\Controller\SyncController;
use Casamiza\Http\Controller\TeamController;
use Casamiza\Http\Middleware\AuthMiddleware;
use Casamiza\Http\Middleware\CsrfOriginMiddleware;
use Casamiza\Http\Middleware\GuestAuthMiddleware;
use Casamiza\Http\Middleware\RoleMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return static function (App $app): void {
    $app->get('/health', HealthController::class);

    $app->group('/v1', function (RouteCollectorProxy $v1): void {
        // Publiques : le cookie de refresh impose le contrôle d'origine (CSRF).
        $v1->group('/auth', function (RouteCollectorProxy $auth): void {
            $auth->post('/login', [AuthController::class, 'login']);
            $auth->post('/refresh', [AuthController::class, 'refresh']);
            $auth->post('/logout', [AuthController::class, 'logout']);
            $auth->post('/activation', [AuthController::class, 'inspectActivation']);
            $auth->post('/activate', [AuthController::class, 'activate']);
            $auth->post('/forgot-password', [AuthController::class, 'forgotPassword']);
            $auth->post('/reset-password', [AuthController::class, 'resetPassword']);
        })->add(CsrfOriginMiddleware::class);

        // Webhooks Guesty : public, authentifié par la clé de l'adresse et la signature Svix (voir GuestyWebhookReceiver).
        $v1->post('/webhooks/guesty/{key}', [GuestyWebhookController::class, 'receive']);

        // Webhooks Stripe : public ; l'adresse désigne le tenant, la signature Stripe authentifie (voir StripeWebhookReceiver).
        $v1->post('/webhooks/stripe/{tenant}', [StripeWebhookController::class, 'receive']);

        // Guest-app (voyageurs) : jeton Bearer d'audience `casamiza-guest`, pas de cookie, CORS propre (adresse d'un tenant).
        // Le tenant d'une session vient du jeton du lien ; l'habillage public est lu par le slug de l'adresse.
        $v1->group('/guest', function (RouteCollectorProxy $guest): void {
            $guest->get('/branding', [GuestBrandingController::class, 'show']);
            $guest->get('/branding/logo', [GuestBrandingController::class, 'logo']);
            $guest->post('/session', [GuestSessionController::class, 'create']);
            // Lecture d'une vidéo : l'adresse porte son propre jeton signé (un <video> n'envoie pas d'en-tête Authorization).
            $guest->get('/media/{token}', [GuestKnowledgeController::class, 'stream']);

            $guest->group('', function (RouteCollectorProxy $authenticated): void {
                $authenticated->get('/me', [GuestMeController::class, 'show']);
                $authenticated->get('/services', [GuestServicesController::class, 'index']);
                $authenticated->get('/orders', [GuestOrderController::class, 'index']);
                $authenticated->post('/orders', [GuestOrderController::class, 'create']);
                $authenticated->get('/property-photo', [GuestPhotoController::class, 'show']);
                $authenticated->get('/guide', [GuestGuideController::class, 'show']);
                $authenticated->get('/knowledge', [GuestKnowledgeController::class, 'index']);
                $authenticated->get('/knowledge/media/{mediaId}/file', [GuestKnowledgeController::class, 'file']);
                $authenticated->post('/knowledge/media/{mediaId}/link', [GuestKnowledgeController::class, 'link']);
                $authenticated->get('/arrival-steps/{position:[0-9]{1,3}}', [GuestArrivalStepController::class, 'show']);
            })->add(GuestAuthMiddleware::class);
        });

        // Authentifiées : le tenant vient du JWT. Restreindre un rôle : ->add(new RoleMiddleware(Role::Admin)).
        $v1->group('', function (RouteCollectorProxy $api): void {
            $api->get('/me', [MeController::class, 'show']);
            $api->patch('/me', [MeController::class, 'update']);

            // Catalogue des ventes additionnelles : lecture pour tous les membres, modification (prix compris) pour les administrateurs.
            $api->get('/services', [ServiceController::class, 'index']);
            $api->group('/services', function (RouteCollectorProxy $services): void {
                $services->post('', [ServiceController::class, 'create']);
                $services->patch('/{id}', [ServiceController::class, 'update']);
                $services->delete('/{id}', [ServiceController::class, 'remove']);
            })->add(new RoleMiddleware(Role::Admin));

            // Ventes : liste et suivi pour tous les membres ; annulation (avec remboursement) pour les administrateurs.
            $api->get('/sales', [SaleController::class, 'index']);
            $api->patch('/sales/{id}', [SaleController::class, 'update']);
            $api->post('/sales/{id}/cancel', [SaleController::class, 'cancel'])->add(new RoleMiddleware(Role::Admin));
            $api->post('/sales/{id}/refund', [SaleController::class, 'refund'])->add(new RoleMiddleware(Role::Admin));

            // Matériel prêté aux voyageurs : lecture et ajustements (casse, perte) pour tous les membres ; création, modification
            // et suppression pour les administrateurs (décidé le 19/12/2026).
            $api->get('/stock-items', [StockItemController::class, 'index']);
            $api->get('/stock-items/{id}/adjustments', [StockItemController::class, 'adjustments']);
            $api->post('/stock-items/{id}/adjustments', [StockItemController::class, 'adjust']);
            $api->group('/stock-items', function (RouteCollectorProxy $stock): void {
                $stock->post('', [StockItemController::class, 'create']);
                $stock->patch('/{id}', [StockItemController::class, 'update']);
                $stock->delete('/{id}', [StockItemController::class, 'remove']);
            })->add(new RoleMiddleware(Role::Admin));

            // Lecture de l'équipe : tous les membres ; modification : administrateurs seulement.
            $api->get('/team', [TeamController::class, 'index']);
            $api->group('/team', function (RouteCollectorProxy $team): void {
                $team->post('', [TeamController::class, 'invite']);
                $team->patch('/{id}', [TeamController::class, 'update']);
                $team->post('/{id}/invitation', [TeamController::class, 'resendInvitation']);
                $team->delete('/{id}', [TeamController::class, 'remove']);
            })->add(new RoleMiddleware(Role::Admin));

            // Propriétaires et logements (importés de Guesty) : tous les membres ; la synchronisation aussi.
            $api->get('/owners', [OwnerController::class, 'index']);
            $api->get('/properties', [PropertyController::class, 'index']);
            $api->get('/properties/{id}', [PropertyController::class, 'show']);
            $api->get('/properties/{id}/cover', [PropertyController::class, 'cover']);
            $api->get('/properties/{id}/arrival-steps/{position:[0-9]{1,3}}', [PropertyController::class, 'arrivalStep']);

            // Photos du chemin d'arrivée : lecture et modification par les administrateurs et les gestionnaires.
            $api->get('/properties/{id}/arrival-steps', [PropertyArrivalStepController::class, 'index']);
            $api->post('/properties/{id}/arrival-steps', [PropertyArrivalStepController::class, 'add']);
            $api->put('/properties/{id}/arrival-steps/order', [PropertyArrivalStepController::class, 'reorder']);
            $api->get('/properties/{id}/arrival-steps/{stepId}/file', [PropertyArrivalStepController::class, 'file']);
            $api->post('/properties/{id}/arrival-steps/{stepId}/file', [PropertyArrivalStepController::class, 'replacePhoto']);
            $api->delete('/properties/{id}/arrival-steps/{stepId}', [PropertyArrivalStepController::class, 'remove']);

            // Base de connaissance des logements : catégories d'informations, texte interne et médias. Administrateurs et
            // gestionnaires (décidé le 28/11/2026), y compris pour créer et supprimer une catégorie personnalisée.
            $api->get('/knowledge/categories', [KnowledgeCategoryController::class, 'index']);
            $api->post('/knowledge/categories', [KnowledgeCategoryController::class, 'create']);
            $api->put('/knowledge/categories/order', [KnowledgeCategoryController::class, 'reorder']);
            $api->patch('/knowledge/categories/{id}', [KnowledgeCategoryController::class, 'update']);
            $api->delete('/knowledge/categories/{id}', [KnowledgeCategoryController::class, 'remove']);
            $api->get('/properties/{id}/knowledge', [PropertyKnowledgeController::class, 'show']);
            $api->put('/properties/{id}/knowledge/{categoryId}/text', [PropertyKnowledgeController::class, 'setText']);
            $api->post('/properties/{id}/knowledge/{categoryId}/media', [PropertyKnowledgeController::class, 'addMedia']);
            $api->put('/properties/{id}/knowledge/{categoryId}/media-order', [PropertyKnowledgeController::class, 'reorder']);
            $api->patch('/properties/{id}/knowledge/media/{mediaId}', [PropertyKnowledgeController::class, 'setLabel']);
            $api->delete('/properties/{id}/knowledge/media/{mediaId}', [PropertyKnowledgeController::class, 'removeMedia']);
            $api->get('/properties/{id}/knowledge/media/{mediaId}/file', [PropertyKnowledgeController::class, 'file']);
            $api->post('/sync/guesty', [SyncController::class, 'guesty']);
            // Réservations d'un mois (check-out), réimportées de Guesty : tous les membres.
            $api->post('/sync/reservations', [SyncController::class, 'reservations']);

            // Réservations (importées de Guesty, montants calculés) : tous les membres ; recherche, filtres et pagination côté API.
            $api->get('/reservations', [ReservationController::class, 'index']);
            // Lien guest-app d'une réservation (accès au Wi-Fi et aux codes) : tous les membres.
            $api->post('/reservations/{id}/guest-link', [GuestLinkController::class, 'show']);

            // Recherche globale (barre du haut) : tous les membres ; les factures n'y figurent que pour un administrateur.
            $api->get('/search', [SearchController::class, 'index']);

            // Suivi mensuel d'un propriétaire : prestations supplémentaires et statut de facturation, tous les membres.
            $api->get('/owners/{ownerId}/extras', [ExtraController::class, 'index']);
            $api->post('/owners/{ownerId}/extras', [ExtraController::class, 'create']);
            $api->patch('/owners/{ownerId}/extras/{id}', [ExtraController::class, 'update']);
            $api->delete('/owners/{ownerId}/extras/{id}', [ExtraController::class, 'remove']);
            $api->get('/statements', [StatementController::class, 'index']);
            $api->put('/owners/{id}/statements/{month}/nothing-to-invoice', [StatementController::class, 'nothingToInvoice']);

            // Factures : administrateurs seulement (chiffres de l'entreprise).
            $api->group('/invoices', function (RouteCollectorProxy $invoices): void {
                $invoices->get('', [InvoiceController::class, 'index']);
                $invoices->post('', [InvoiceController::class, 'create']);
                $invoices->post('/preview', [InvoiceController::class, 'preview']);
                $invoices->patch('/{id}/payment', [InvoiceController::class, 'payment']);
                $invoices->get('/{id}/pdf', [InvoiceController::class, 'pdf']);
                $invoices->get('/{id}/recap-pdf', [InvoiceController::class, 'recapPdf']);
                $invoices->get('/{id}/json', [InvoiceController::class, 'snapshot']);
            })->add(new RoleMiddleware(Role::Admin));

            // Journal d'audit : administrateurs seulement.
            $api->get('/audit-log', [AuditLogController::class, 'index'])->add(new RoleMiddleware(Role::Admin));

            // Coûts logiciels : relevés de Beyond Pricing (du 12 au 12), un CSV par relevé, administrateurs seulement.
            $api->group('/costs/beyond/statements', function (RouteCollectorProxy $beyond): void {
                $beyond->get('', [CostController::class, 'statements']);
                $beyond->get('/{start}', [CostController::class, 'statement']);
                // POST multipart (champs `file` et `apply`) : `apply=false` simule, `apply=true` écrit.
                $beyond->post('/{start}/import', [CostController::class, 'import']);
                // Rejoue le CSV conservé (JSON : `apply`).
                $beyond->post('/{start}/reprocess', [CostController::class, 'reprocess']);
                $beyond->get('/{start}/file', [CostController::class, 'file']);
            })->add(new RoleMiddleware(Role::Admin));

            // Coûts logiciels : factures de Guesty (export xlsx, en dollars), administrateurs seulement.
            $api->group('/costs/guesty', function (RouteCollectorProxy $guesty): void {
                $guesty->get('/invoices', [GuestyCostController::class, 'invoices']);
                $guesty->get('/invoices/{number}', [GuestyCostController::class, 'invoice']);
                $guesty->get('/invoices/{number}/file', [GuestyCostController::class, 'file']);
                $guesty->delete('/invoices/{number}', [GuestyCostController::class, 'delete']);
                // POST multipart (champs `file` et `apply`) : `apply=false` simule, `apply=true` écrit.
                $guesty->post('/import', [GuestyCostController::class, 'import']);
            })->add(new RoleMiddleware(Role::Admin));

            // Tableau de bord : chiffres figés des factures, administrateurs seulement.
            $api->get('/dashboard', [DashboardController::class, 'index'])->add(new RoleMiddleware(Role::Admin));

            // Statistiques d'un propriétaire : chiffres figés de ses factures, administrateurs seulement.
            $api->get('/owners/{id}/stats', [OwnerStatsController::class, 'show'])->add(new RoleMiddleware(Role::Admin));

            // Saisies locales du propriétaire (SIRET, raison sociale, clé Stripe en écriture seule) : administrateurs seulement.
            $api->group('/owners', function (RouteCollectorProxy $owners): void {
                $owners->patch('/{id}', [OwnerController::class, 'update']);
                // Récapitulatif d'un mois pas encore facturé (PDF calculé à la demande, non conservé).
                $owners->post('/{id}/recap', [InvoiceController::class, 'draftRecap']);
                // E-mail de la facture et/ou du récapitulatif d'un mois (MailerSend) : préparation, puis envoi.
                $owners->get('/{id}/email', [OwnerEmailController::class, 'show']);
                $owners->post('/{id}/email', [OwnerEmailController::class, 'send']);
                $owners->delete('/{id}/stripe-key', [OwnerController::class, 'removeStripeKey']);
            })->add(new RoleMiddleware(Role::Admin));

            // Affectation d'un logement à un propriétaire de Casamiza (deux entités à facturer pour un même portail Guesty) : administrateurs seulement.
            $api->patch('/properties/{id}', [PropertyController::class, 'update'])->add(new RoleMiddleware(Role::Admin));

            // Identité de l'entreprise (mentions légales, contact, modèles d'e-mail, logo) : administrateurs seulement.
            $api->group('/settings/company', function (RouteCollectorProxy $company): void {
                $company->get('', [CompanyController::class, 'show']);
                $company->patch('', [CompanyController::class, 'update']);
                $company->get('/logo', [CompanyController::class, 'logo']);
                // POST et non PUT : PHP ne remplit `$_FILES` que pour un POST multipart.
                $company->post('/logo', [CompanyController::class, 'uploadLogo']);
                $company->delete('/logo', [CompanyController::class, 'removeLogo']);
            })->add(new RoleMiddleware(Role::Admin));

            // Services tiers (Guesty…) : administrateurs seulement, les secrets ne sont jamais renvoyés.
            $api->group('/settings/integrations', function (RouteCollectorProxy $integrations): void {
                $integrations->get('', [IntegrationController::class, 'index']);
                // Lecture en direct du compte Guesty (panneau de réglages).
                $integrations->get('/guesty/webhooks', [GuestySettingsController::class, 'webhooks']);
                $integrations->post('/guesty/webhooks', [GuestySettingsController::class, 'activateWebhook']);
                $integrations->delete('/guesty/webhooks/{id}', [GuestySettingsController::class, 'deactivateWebhook']);
                $integrations->get('/guesty/custom-fields', [GuestySettingsController::class, 'customFields']);
                // Stripe : adresse du webhook et domaine de la guest-app.
                $integrations->get('/stripe/setup', [StripeSettingsController::class, 'setup']);
                $integrations->post('/stripe/domain', [StripeSettingsController::class, 'registerDomain']);
                $integrations->put('/{provider}', [IntegrationController::class, 'save']);
                $integrations->post('/{provider}/check', [IntegrationController::class, 'check']);
                $integrations->delete('/{provider}', [IntegrationController::class, 'remove']);
            })->add(new RoleMiddleware(Role::Admin));
        })->add(AuthMiddleware::class);
    });
};

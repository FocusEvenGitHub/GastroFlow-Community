<?php

declare(strict_types=1);

namespace App;

use Slim\App;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Controllers\MenuController;
use App\Controllers\OrderController;
use App\Controllers\AuditLogController;
use App\Controllers\AuthController;
use App\Controllers\FiscalController;
use App\Controllers\HealthController;
use App\Controllers\KitchenController;
use App\Controllers\IngredientController;
use App\Controllers\LogController;
use App\Controllers\PrinterController;
use App\Controllers\ReportController;
use App\Controllers\SettingsController;
use App\Controllers\VersionController;
use App\Logging\RequestContext;
use App\Middleware\JwtMiddleware;
use App\Middleware\RoleMiddleware;
use App\Services\LoginThrottleService;
use App\Validators\AuthValidator;
use Psr\Log\LoggerInterface;

class Routes
{
    public function register(App $app): void
    {
        // Empty counts as unset (spec 082): `.env.example` ships `JWT_SECRET=`, and `??` alone
        // let that through — the app booted and only the Admin login failed.
        $secret = (string) ($_ENV['JWT_SECRET'] ?? '');
        if (trim($secret) === '') {
            throw new \RuntimeException('JWT_SECRET environment variable is not set.');
        }
        // JwtMiddleware takes a scalar $secret, so it can't be autowired by class name like a
        // controller — built manually here, same as before spec 042, just now also handed the
        // container's shared RequestContext so a successful decode can record user_id.
        $jwt = new JwtMiddleware($secret, $app->getContainer()?->get(RequestContext::class));

        $app->get('/', function (Request $request, Response $response) {
            return $response->withHeader('Location', '/cashier/')->withStatus(302);
        });

        // Sem autenticação, de propósito (spec 044): ferramentas de infraestrutura que
        // fazem o probe não têm como apresentar um JWT.
        $app->get('/health/live', [HealthController::class, 'live']);
        $app->get('/health/ready', [HealthController::class, 'ready']);

        // Público e sem middleware, de propósito: só um indicador cosmético de
        // versão para o rodapé do caixa/cozinha/admin, nenhum dado sensível.
        $app->get('/version', [VersionController::class, 'current']);

        $app->group('/api', function ($group) {
            $group->get('/menu', [MenuController::class, 'index']);
            $group->patch('/menu/reorder', [MenuController::class, 'reorder']);
            $group->get('/orders', [OrderController::class, 'index']);
            $group->post('/orders', [OrderController::class, 'store']);
            $group->patch('/orders/{id}', [OrderController::class, 'update']);
            $group->post('/orders/{id}/items', [OrderController::class, 'addItem']);
            $group->patch('/orders/{id}/items/{itemId}', [OrderController::class, 'updateItem']);
            $group->delete('/orders/{id}/items/{itemId}', [OrderController::class, 'removeItem']);
            $group->post('/orders/{id}/print', [OrderController::class, 'print']);
            $group->post('/orders/{id}/complete', [OrderController::class, 'complete']);
            $group->post('/orders/{id}/uncomplete', [OrderController::class, 'uncomplete']);
            $group->post('/orders/{id}/cancel', [OrderController::class, 'cancel']);
            $group->get('/orders/next-number', [OrderController::class, 'nextNumber']);
            $group->put('/orders/{id}/payment', [OrderController::class, 'updatePayment']);
            // Público, só um booleano: o caixa decide se mostra o switch "Nota fiscal" (spec 092).
            $group->get('/fiscal/enabled', [FiscalController::class, 'enabled']);
            $group->get('/kitchen/food-summary', [KitchenController::class, 'foodCategorySummary']);
            // Teto do desconto por item (spec 058) — público pelo mesmo motivo de /menu.
            $group->get('/settings/discount', [SettingsController::class, 'discountSettings']);
            // Público pelo mesmo motivo que as rotas acima (spec 018): cozinha e caixa não
            // têm login, e são exatamente elas que precisam consultar/reativar (spec 039).
            $group->get('/printer/status', [PrinterController::class, 'status']);
            $group->post('/printer/reset', [PrinterController::class, 'reset']);
        });

        $container = $app->getContainer();
        $app->post('/api/login', function ($request, $response) use ($secret, $container) {
            $controller = new AuthController(
                $secret,
                new AuthValidator(),
                new LoginThrottleService(),
                $container?->get(LoggerInterface::class)
            );
            return $controller->login($request, $response);
        });

        $app->patch('/api/admin/account/password', function ($request, $response) use ($secret) {
            $controller = new AuthController($secret, new AuthValidator());
            return $controller->changePassword($request, $response);
        })->add($jwt);

        $adminOrManager = fn () => new RoleMiddleware(['admin', 'manager']);
        $adminOnly = fn () => new RoleMiddleware(['admin']);

        $app->group('/api/admin', function ($group) use ($adminOrManager, $adminOnly) {
            $group->get('/menu', [MenuController::class, 'index'])->add($adminOrManager());
            $group->post('/items', [MenuController::class, 'store'])->add($adminOrManager());
            $group->patch('/items/{id}', [MenuController::class, 'updateItem'])->add($adminOrManager());
            $group->get('/items/{id}/components', [MenuController::class, 'getComponents'])->add($adminOrManager());
            $group->put('/items/{id}/components', [MenuController::class, 'updateComponents'])->add($adminOrManager());
            $group->delete('/items/{id}', [MenuController::class, 'delete'])->add($adminOrManager());
            $group->get('/ingredients', [IngredientController::class, 'index'])->add($adminOrManager());
            $group->post('/ingredients', [IngredientController::class, 'store'])->add($adminOrManager());
            $group->put('/ingredients/{id}', [IngredientController::class, 'update'])->add($adminOrManager());
            $group->delete('/ingredients/{id}', [IngredientController::class, 'destroy'])->add($adminOrManager());
            $group->get('/settings', [SettingsController::class, 'getSettings'])->add($adminOnly());
            $group->put('/settings', [SettingsController::class, 'updateSettings'])->add($adminOnly());
            $group->post('/settings/logo', [SettingsController::class, 'uploadLogo'])->add($adminOnly());
            $group->get('/logs', [LogController::class, 'getLogs'])->add($adminOnly());
            $group->get('/audit-log', [AuditLogController::class, 'index'])->add($adminOnly());
            $group->post('/settings/test-print', [PrinterController::class, 'testPrint'])->add($adminOnly());
            $group->get('/fiscal/status', [FiscalController::class, 'status'])->add($adminOnly());
            $group->get('/reports/sales', [ReportController::class, 'sales'])->add($adminOrManager());
            $group->get('/reports/top-items', [ReportController::class, 'topItems'])->add($adminOrManager());
            $group->get('/reports/main-dishes', [ReportController::class, 'mainDishes'])->add($adminOrManager());
            $group->get('/reports/dining-options', [ReportController::class, 'diningOptions'])->add($adminOrManager());
            $group->get('/reports/summary', [ReportController::class, 'summary'])->add($adminOrManager());
            $group->get('/reports/peak-hours', [ReportController::class, 'peakHours'])->add($adminOrManager());
            $group->get('/reports/prep-time', [ReportController::class, 'prepTime'])->add($adminOrManager());
            $group->get('/reports/month-comparison', [ReportController::class, 'monthlyComparison'])->add($adminOrManager());
            $group->get('/reports/discounts', [ReportController::class, 'discounts'])->add($adminOrManager());
        })->add($jwt);
    }
}

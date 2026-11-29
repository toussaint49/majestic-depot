<?php

use App\Exceptions\CashSessionException;
use App\Exceptions\ExpenseException;
use App\Exceptions\InsufficientPackagingException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\MissingPackagingException;
use App\Exceptions\PurchaseException;
use App\Exceptions\SaleException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API : une règle métier refusée renvoie 422 avec le message affichable.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $business = [
                SaleException::class, PurchaseException::class, ExpenseException::class,
                CashSessionException::class, InsufficientStockException::class,
                MissingPackagingException::class, InsufficientPackagingException::class,
                InvalidArgumentException::class,
            ];
            foreach ($business as $class) {
                if ($e instanceof $class) {
                    return response()->json(['error' => $e->getMessage()], 422);
                }
            }
            $missing = $e instanceof ModelNotFoundException ? $e : $e->getPrevious();
            if ($missing instanceof ModelNotFoundException) {
                return response()->json(['error' => 'Élément introuvable : '.class_basename($missing->getModel()).' '.implode(',', $missing->getIds())], 404);
            }

            return null;
        });
    })->create();

<?php

namespace Montelibero\BSN\Routes;

use DI\Container;
use Montelibero\BSN\AccountsManager;
use Montelibero\BSN\BSN;
use Montelibero\BSN\Controllers\AccountsController;
use Montelibero\BSN\Controllers\ApiController;
use Montelibero\BSN\Controllers\ApiContactsController;
use Montelibero\BSN\Controllers\FederationController;
use Montelibero\BSN\Controllers\GraphController;
use Montelibero\BSN\Controllers\HomeController;
use Montelibero\BSN\Controllers\McpController;
use Montelibero\BSN\Controllers\SearchController;
use Montelibero\BSN\Controllers\SignController;
use Montelibero\BSN\Controllers\SingleAccountEditTagsController;
use Montelibero\BSN\Controllers\TfmController;
use Montelibero\BSN\Controllers\TransactionsController;
use Montelibero\BSN\Controllers\WhoAreYouController;
use Montelibero\BSN\RequestSession;
use Montelibero\BSN\ReturnTo;
use Montelibero\BSN\Telegram\TelegramWebhookController;
use Pecee\SimpleRouter\SimpleRouter;
use Montelibero\BSN\WebApp;

class RootRoutes
{
    public static function register(Container $Container, BSN $BSN, AccountsManager $AccountsManager): void
    {
        SimpleRouter::get('/', function () use ($Container) {
            return $Container->get(HomeController::class)->Index();
        })->name('root');

        SimpleRouter::post('/telegram/webhook', function () use ($Container) {
            return $Container->get(TelegramWebhookController::class)->receive();
        });

        SimpleRouter::get('/search/', function () use ($Container) {
            return $Container->get(SearchController::class)->Search();
        });
        SimpleRouter::get('/graph', function () use ($Container) {
            return $Container->get(GraphController::class)->Graph();
        });

        SimpleRouter::group(['prefix' => '/login'], function () use ($Container) {
            LoginRouter::register($Container);
        });
        SimpleRouter::get('/logout', function () use ($Container) {
            $return_to = ReturnTo::resolve([
                $_GET['return_to'] ?? null,
                $_SERVER['HTTP_REFERER'] ?? null,
            ]);
            $Container->get(RequestSession::class)->destroy();
            SimpleRouter::response()->redirect($return_to, 302);
        });
        SimpleRouter::group(['prefix' => '/accounts'], function () use ($Container) {
            AccountsRoutes::register($Container);
        });
        SimpleRouter::group(['prefix' => '/tokens'], function () use ($Container) {
            TokensRoutes::register($Container);
        });
        SimpleRouter::group(['prefix' => '/transactions'], function () use ($Container) {
            TransactionsRoutes::register($Container);
        });
        SimpleRouter::get('/token/{path?}', self::getRedirectCallbackTo('/tokens'))->where(['path' => '.*']);
        SimpleRouter::get('/assets/{path?}', self::getRedirectCallbackTo('/tokens'))->where(['path' => '.*']);
        SimpleRouter::get('/asset/{path?}', self::getRedirectCallbackTo('/tokens'))->where(['path' => '.*']);
        SimpleRouter::group(['prefix' => '/tags'], function () use ($Container) {
            TagsRouter::register($Container);
        });
        // Редирект всех запросов /contracts/* на /documents/*
        SimpleRouter::get('/contracts/{path?}', self::getRedirectCallbackTo('/documents'))->where(['path' => '.*']);

        SimpleRouter::group(['prefix' => '/documents'], function () use ($Container) {
            DocumentsRoutes::register($Container);
        });
        SimpleRouter::group(['prefix' => '/mtla'], function () use ($Container) {
            MtlaRouter::register($Container);
        });
        SimpleRouter::get('/tfm/', function () use ($Container) {
            return $Container->get(TfmController::class)->index();
        });
        SimpleRouter::group(['prefix' => '/contacts'], function () use ($Container) {
            ContactsRouter::register($Container);
        });
        SimpleRouter::match(['get', 'post'], '/crowd/{path?}', self::getRedirectCallbackTo('/mtla/crowd'))->where(['path' => '.*']);
        SimpleRouter::group(['prefix' => '/editor'], function () use ($Container) {
            Editor2Router::register($Container);
        });
        SimpleRouter::match(['get', 'post'], '/editor2/{path?}', self::getRedirectCallbackToWithoutPath('/editor'))->where(['path' => '.*']);
        SimpleRouter::group(['prefix' => '/tools'], function () use ($Container) {
            ToolsRouter::register($Container);
        });
        SimpleRouter::group(['prefix' => '/admin'], function () use ($Container) {
            AdminRoutes::register($Container);
        });

        SimpleRouter::match(['get', 'post'], '/preferences', function () use ($Container) {
            return $Container->get(WebApp::class)->Preferences();
        });
        SimpleRouter::get('/who_are_you/modal', function () use ($Container) {
            return $Container->get(WhoAreYouController::class)->Modal();
        });
        SimpleRouter::post('/who_are_you/ignore_option', function () use ($Container) {
            return $Container->get(WhoAreYouController::class)->IgnoreOption();
        });
        SimpleRouter::get('/who_are_you', function () use ($Container) {
            return $Container->get(WhoAreYouController::class)->WhoAreYou();
        });
        SimpleRouter::match(['get', 'post'], '/preferences/api', function () use ($Container) {
            return $Container->get(ApiController::class)->PreferencesApi();
        });
        SimpleRouter::get('/defaults', function() {
            SimpleRouter::response()->redirect('/preferences', 301);
        });
        SimpleRouter::post('/sign', function () use ($Container) {
            return $Container->get(SignController::class)->Sign();
        });
        SimpleRouter::get('/federation', function() use ($Container) {
            return $Container->get(FederationController::class)->Federation();
        });
        SimpleRouter::group(['prefix' => '/api'], function () use ($Container) {
            ApiRoutes::register($Container);
        });
        SimpleRouter::post('/mcp', function () use ($Container) {
            return $Container->get(McpController::class)->Handle();
        })->name('mcp');
        SimpleRouter::get('/mcp', function () use ($Container) {
            return $Container->get(McpController::class)->MethodNotAllowed();
        });
        SimpleRouter::get('/{username}/operations', function($username) use ($Container, $BSN, $AccountsManager) {
            $has_at = str_starts_with($username, '@');
            $username = trim($username, '@');
            $account_id = $AccountsManager->fetchAccountIdByUsername($username);
            if ($account_id ?? null) {
                $Account = $BSN->makeAccountById($account_id);
                $query_string = $_SERVER['QUERY_STRING'] ?? '';
                if ($Account->getUsername() === $username && $has_at) {
                    return $Container->get(TransactionsController::class)->AccountOperations($account_id);
                }
                $redirect_url = '/@' . $Account->getUsername() . '/operations';
                if ($query_string) {
                    $redirect_url .= '?' . $query_string;
                }
                SimpleRouter::response()->redirect($redirect_url, 302);
                return null;
            }

            SimpleRouter::response()->httpCode(404);
            return null;
        })->where(['username' => '\@?[a-zA-Z0-9_]+']);

        SimpleRouter::match(['get', 'post'], '/{username}/edit_tags', function($username) use ($Container, $BSN, $AccountsManager) {
            $has_at = str_starts_with($username, '@');
            $username = trim($username, '@');
            $account_id = $AccountsManager->fetchAccountIdByUsername($username);
            if ($account_id ?? null) {
                $Account = $BSN->makeAccountById($account_id);
                $query_string = $_SERVER['QUERY_STRING'] ?? '';
                if ($Account->getUsername() === $username && $has_at) {
                    return $Container->get(SingleAccountEditTagsController::class)->EditTags($account_id);
                }
                $redirect_url = '/@' . $Account->getUsername() . '/edit_tags';
                if ($query_string) {
                    $redirect_url .= '?' . $query_string;
                }
                SimpleRouter::response()->redirect($redirect_url, 302);
                return null;
            }

            SimpleRouter::response()->httpCode(404);
            return null;
        })->where(['username' => '\@?[a-zA-Z0-9_]+']);

        // Обработка "динамического" маршрута для user
        SimpleRouter::get('/{username}', function($username) use ($Container, $BSN, $AccountsManager) {
            $has_at = str_starts_with($username, '@');
            $username = trim($username, '@');
            $account_id = $AccountsManager->fetchAccountIdByUsername($username);
            if ($account_id ?? null) {
                $Account = $BSN->makeAccountById($account_id);
                if ($Account->getUsername() === $username && $has_at) {
                    return $Container->get(AccountsController::class)->Account($account_id);
                } else {
                    SimpleRouter::response()->redirect('/@' . $Account->getUsername(), 302);
                }
            }

            SimpleRouter::response()->httpCode(404);
            return null;
        })->where(['username' => '\@?[a-zA-Z0-9_]+']);
    }

    private static function getRedirectCallbackTo(string $redirect_url): callable {
        return function ($path = '') use ($redirect_url) {
            $query_string = $_SERVER['QUERY_STRING'] ?? '';
            if (!empty($path)) {
                $redirect_url .= '/' . $path;
            }
            if (!empty($query_string)) {
                $redirect_url .= '?' . $query_string;
            }
            SimpleRouter::response()->redirect($redirect_url, 301);
        };
    }

    private static function getRedirectCallbackToWithoutPath(string $redirect_url): callable {
        return function () use ($redirect_url) {
            $query_string = $_SERVER['QUERY_STRING'] ?? '';
            if (!empty($query_string)) {
                $redirect_url .= '?' . $query_string;
            }
            SimpleRouter::response()->redirect($redirect_url, 301);
        };
    }
}

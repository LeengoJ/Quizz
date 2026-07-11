<?php

declare(strict_types=1);

namespace app\tests\Unit;

use app\components\ApiResponse;
use app\components\JwtHelper;
use app\controllers\AuthController;
use app\controllers\QuestionController;
use app\controllers\QuizController;
use app\controllers\SessionController;
use app\controllers\SubmissionController;
use app\filters\AuthFilter;
use Codeception\Test\Unit;
use Yii;
use yii\web\Response;

final class Phase3ApiTest extends Unit
{
    protected function _before(): void
    {
        parent::_before();
        Yii::$app->response->clear();
        Yii::$app->response->format = Response::FORMAT_HTML;
        Yii::$app->response->statusCode = 200;
        putenv('JWT_SECRET=phase3-test-secret-long-enough-for-hs256-signing-20260707');
        putenv('JWT_EXPIRY=3600');
    }

    public function testApiResponseSuccessErrorAndPaginationFormats(): void
    {
        $success = ApiResponse::success(['id' => 1], 'OK');
        self::assertSame(200, $success->statusCode);
        self::assertSame(Response::FORMAT_JSON, $success->format);
        self::assertSame(['success' => true, 'data' => ['id' => 1], 'message' => 'OK', 'errors' => null], $success->data);

        $error = ApiResponse::error('Bad request', ['field' => ['Invalid']], 400);
        self::assertSame(400, $error->statusCode);
        self::assertFalse($error->data['success']);
        self::assertSame(['field' => ['Invalid']], $error->data['errors']);

        $page = ApiResponse::paginated([['id' => 1]], 21, 2, 10);
        self::assertTrue($page->data['success']);
        self::assertSame(21, $page->data['pagination']['total_count']);
        self::assertSame(3, $page->data['pagination']['total_pages']);
        self::assertTrue($page->data['pagination']['has_previous']);
        self::assertTrue($page->data['pagination']['has_next']);
    }

    public function testJwtHelperGeneratesAndValidatesBearerToken(): void
    {
        $token = JwtHelper::generateToken(123, 'teacher', ['scope' => 'phase3']);
        self::assertNotEmpty($token);

        $payload = JwtHelper::validateToken($token);
        self::assertNotNull($payload);
        self::assertSame(123, (int) $payload->sub);
        self::assertSame('teacher', $payload->role);
        self::assertSame('phase3', $payload->scope);

        self::assertSame(123, JwtHelper::getUserId($token));
        self::assertNull(JwtHelper::validateToken($token . '.tampered'));
    }

    public function testAuthFilterDefaultsAndRoleConfiguration(): void
    {
        $filter = new AuthFilter();
        self::assertFalse($filter->optional);
        self::assertSame([], $filter->roles);

        $filter->optional = true;
        $filter->roles = ['admin', 'teacher'];
        self::assertTrue($filter->optional);
        self::assertSame(['admin', 'teacher'], $filter->roles);
    }

    public function testPhase3ControllersExposeRequiredActions(): void
    {
        foreach ([
            QuizController::class => ['actionIndex', 'actionCreate', 'actionView', 'actionUpdate', 'actionDelete', 'actionPublish'],
            QuestionController::class => ['actionCreate', 'actionUpdate', 'actionDelete', 'actionReorder'],
            SessionController::class => ['actionCreate', 'actionView', 'actionJoin', 'actionStart', 'actionEnd'],
            SubmissionController::class => ['actionStartQuiz', 'actionSaveAnswer', 'actionSubmit', 'actionResult'],
            AuthController::class => ['actionRegister', 'actionLogin', 'actionLogout'],
        ] as $class => $methods) {
            foreach ($methods as $method) {
                self::assertTrue(method_exists($class, $method), "{$class}::{$method} is missing");
            }
        }
    }

    public function testControllerBehaviorsIncludeAuthAndHttpVerbFilters(): void
    {
        $controllers = [
            new QuizController('quiz', Yii::$app),
            new QuestionController('question', Yii::$app),
            new SessionController('session', Yii::$app),
            new SubmissionController('submission', Yii::$app),
            new AuthController('auth', Yii::$app),
        ];

        foreach ($controllers as $controller) {
            $behaviors = $controller->behaviors();
            self::assertArrayHasKey('verbs', $behaviors, get_class($controller) . ' should define HTTP verb restrictions');
        }

        self::assertArrayHasKey('auth', $controllers[0]->behaviors());
        self::assertArrayHasKey('auth', $controllers[1]->behaviors());
        self::assertArrayHasKey('auth', $controllers[2]->behaviors());
        self::assertArrayHasKey('auth', $controllers[3]->behaviors());
    }
}

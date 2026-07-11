<?php

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/db.php';
$redis = require __DIR__ . '/redis.php';

$config = [
    'id' => 'kyna-quiz',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log'],
    'container' => [
        'singletons' => [
            \yii\mail\MailerInterface::class => [
                'class' => \yii\symfonymailer\Mailer::class,
                // send all mails to a file by default.
                'useFileTransport' => true,
                'viewPath' => '@app/mail',
            ],
        ],
    ],
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
    ],
    'components' => [
        'request' => [
            // !!! insert a secret key in the following (if it is empty) - this is required by cookie validation
            'cookieValidationKey' => 'IsTjCdRyw_2it9DmTXBqm-In69PUHLuG',
            // Enable JSON body parsing for REST API
            'parsers' => [
                'application/json' => \yii\web\JsonParser::class,
            ],
        ],
        'response' => [
            'class' => \yii\web\Response::class,
            'on beforeSend' => function ($event) {
                $response = $event->sender;
                // CORS headers for all responses
                $response->headers->set('Access-Control-Allow-Origin', '*');
                $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
                $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-API-Key');
                $response->headers->set('Access-Control-Allow-Credentials', 'true');
                // Handle OPTIONS preflight
                if (\Yii::$app->request->isOptions) {
                    $response->statusCode = 204;
                    $response->format = \yii\web\Response::FORMAT_RAW;
                    $response->data = null;
                }
            },
        ],
        'cache' => [
            'class' => \yii\caching\FileCache::class,
        ],
        'session' => [
            'class' => \yii\web\Session::class,
            'savePath' => '@runtime/sessions',
        ],
        'user' => [
            'identityClass' => \app\models\User::class,
            'enableAutoLogin' => true,
        ],
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],
        'mailer' => \yii\mail\MailerInterface::class,
        'log' => [
            'traceLevel' => YII_DEBUG ? 3 : 0,
            'targets' => [
                [
                    'class' => \yii\log\FileTarget::class,
                    'levels' => ['error', 'warning'],
                ],
            ],
        ],
        'db' => $db,
        'redis' => $redis,
        'monolog' => [
            'class' => \app\components\MonologComponent::class,
            'fileLogLevel' => \Monolog\Logger::DEBUG,
            'useJsonFormat' => true,
            'maxLogFiles' => 30,
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
                // ===== API Tester =====
                'GET api-tester'              => 'api-tester/index',
                // ===== Admin Logs =====
                'GET admin/logs'                => 'log/index',
                'GET admin/logs/view'           => 'log/view',
                'GET admin/logs/stats'          => 'log/stats',
                'POST admin/logs/cleanup'       => 'log/cleanup',

                // ===== Auth =====
                'POST auth/register'            => 'auth/register',
                'POST auth/login'               => 'auth/login',
                'POST auth/logout'              => 'auth/logout',
                'GET auth/me'                   => 'auth/me',

                // ===== Quiz =====
                'GET quizzes'                   => 'quiz/index',
                'POST quizzes'                  => 'quiz/create',
                'GET quizzes/<id:\d+>'          => 'quiz/view',
                'PUT quizzes/<id:\d+>'          => 'quiz/update',
                'DELETE quizzes/<id:\d+>'       => 'quiz/delete',
                'POST quizzes/<id:\d+>/publish'   => 'quiz/publish',
                'POST quizzes/<id:\d+>/archive'   => 'quiz/archive',
                'POST quizzes/<id:\d+>/unarchive' => 'quiz/unarchive',
                'GET quizzes/<id:\d+>/results'     => 'quiz/results',
                'GET quizzes/<id:\d+>/statistics'   => 'quiz/statistics',

                // ===== Question =====
                'POST quizzes/<quizId:\d+>/questions'          => 'question/create',
                'PUT questions/<id:\d+>'                       => 'question/update',
                'DELETE questions/<id:\d+>'                    => 'question/delete',
                'POST quizzes/<quizId:\d+>/questions/reorder'  => 'question/reorder',

                // ===== Session =====
                'POST quizzes/<quizId:\d+>/sessions'           => 'session/create',
                'GET sessions/<token>'                         => 'session/view',
                'POST sessions/<token>/join'                   => 'session/join',
                'POST sessions/<token>/start'                  => 'session/start',
                'POST sessions/<token>/end'                    => 'session/end',

                // ===== Submission =====
                'POST sessions/<sessionId:\d+>/start-quiz'     => 'submission/start-quiz',
                'POST submissions/<id:\d+>/save-answer'        => 'submission/save-answer',
                'POST submissions/<id:\d+>/submit'             => 'submission/submit',
                'GET submissions/<id:\d+>/result'              => 'submission/result',
            ],
        ],
    ],
    'params' => $params,
];

if (YII_ENV_DEV) {
    $config['bootstrap'][] = 'debug';
    $config['modules']['debug'] = [
        'class' => \yii\debug\Module::class,
    ];

    $config['bootstrap'][] = 'gii';
    $config['modules']['gii'] = [
        'class' => \yii\gii\Module::class,
    ];
}

return $config;



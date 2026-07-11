<?php

declare(strict_types=1);

namespace app\controllers;

use yii\web\Controller;

class ApiTesterController extends Controller
{
    public function actionIndex(): string
    {
        $this->view->title = 'API Tester';
        return $this->render('index');
    }
}

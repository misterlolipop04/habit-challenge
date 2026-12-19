<?php
// Обработка действий пользователя и загрузка страниц сайта.

declare(strict_types=1);

require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/DailyReward.php';
require_once __DIR__ . '/../models/DailyTask.php';
require_once __DIR__ . '/../models/Challenge.php';
require_once __DIR__ . '/../models/ActivityHistory.php';

class HomeController
{
    private User $userModel;
    private DailyReward $rewardModel;
    private DailyTask $taskModel;
    private Challenge $challengeModel;
    private ActivityHistory $historyModel;
    private const USER_ID = 1; // Учебный сайт пока работает с одним аккаунтом.

    /** Подключает модели приложения. */
    public function __construct(mysqli $conn)
    {
        $this->userModel = new User($conn);
        $this->rewardModel = new DailyReward($conn);
        $this->taskModel = new DailyTask($conn);
        $this->challengeModel = new Challenge($conn);
        $this->historyModel = new ActivityHistory($conn);
    }

    /** Загружает данные главной страницы. */
    public function index(): void
    {
        $user = $this->userModel->getById(self::USER_ID);
        if ($user === null) {
            http_response_code(404);
            echo 'Пользователь не найден';
            return;
        }

        $challenges = $this->challengeModel->listForUser(self::USER_ID);
        $activeChallenge = $this->challengeModel->getActive(self::USER_ID);
        $claimedToday = $this->rewardModel->wasClaimedToday(self::USER_ID);
        $todayTask = $this->taskModel->getToday(self::USER_ID);
        $completedToday = $this->taskModel->wasCompletedToday(self::USER_ID);
        $csrf = $_SESSION['site_csrf'];
        $noticeError = $_SESSION['site_error'] ?? null;
        unset($_SESSION['site_error']);

        require __DIR__ . '/../views/home.php';
    }

    /** Загружает историю активности. */
    public function history(): void
    {
        $user = $this->userModel->getById(self::USER_ID);
        if ($user === null) {
            http_response_code(404);
            echo 'Пользователь не найден';
            return;
        }

        $challenges = $this->challengeModel->listForUser(self::USER_ID);
        $activityHistory = $this->historyModel->getForUser(self::USER_ID);
        require __DIR__ . '/../views/history.php';
    }

    /** Выполняет действие и обрабатывает возможные ошибки. */
    private function execute(callable $operation): never
    {
        try {
            $operation();
        } catch (DomainException $e) {
            $_SESSION['site_error'] = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Habit site error: ' . (string) $e);
            $_SESSION['site_error'] = 'Не удалось выполнить действие.';
        }
        header('Location: /', true, 303);
        exit;
    }

    /** Отмечает ежедневное испытание выполненным. */
    public function completeTask(): never
    {
        $this->execute(function (): void {
            $taskId = filter_var($_POST['task_id'] ?? null,
                FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($taskId)) {
                throw new DomainException('Не выбрано испытание. Обновите страницу.');
            }
            $this->taskModel->complete(self::USER_ID, $taskId);
        });
    }

    /** Переименовывает активный челлендж. */
    public function updateChallengeName(): never
    {
        $this->execute(function (): void {
            $title = $_POST['challenge_name'] ?? null;
            if (!is_string($title)) {
                throw new DomainException('Некорректное название.');
            }
            $this->challengeModel->renameActive(self::USER_ID, $title);
        });
    }

    /** Создаёт новый челлендж. */
    public function createChallenge(): never
    {
        $this->execute(function (): void {
            $title = $_POST['challenge_name'] ?? null;
            if (!is_string($title)) {
                throw new DomainException('Некорректное название.');
            }
            $this->challengeModel->create(self::USER_ID, $title);
        });
    }

    /** Переключает активный челлендж. */
    public function selectChallenge(): never
    {
        $this->execute(function (): void {
            $challengeId = filter_var($_POST['challenge_id'] ?? null,
                FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($challengeId === false || $challengeId === null) {
                throw new DomainException('Не выбран челлендж.');
            }
            $this->challengeModel->select(self::USER_ID, $challengeId);
        });
    }

    /** Сохраняет сегодняшнюю отметку челленджа. */
    public function completeChallenge(): never
    {
        $this->execute(function (): void {
            $challengeId = filter_var($_POST['challenge_id'] ?? null,
                FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($challengeId)) {
                throw new DomainException('Не выбран челлендж.');
            }
            $this->challengeModel->complete(self::USER_ID, $challengeId);
        });
    }
}

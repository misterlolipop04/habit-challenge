# Архитектура Habit Challenge

Документ описывает текущую реализацию учебного веб-приложения Habit Challenge: архитектуру MVC, последовательность обработки запросов и структуру реляционной базы данных MySQL. Диаграммы записаны на языке **Mermaid** и отображаются прямо на GitHub.

## 1. Общая архитектура и MVC

Приложение работает в двух контейнерах Docker Compose: `web` (PHP 8.4 и Apache) и `db` (MySQL 8.4). Веб-интерфейс доступен локально на `127.0.0.1:8081`; данные сохраняются в отдельном Docker-томе `db_data`.

```mermaid
flowchart LR
    Browser["Браузер пользователя"]

    subgraph Web["Контейнер web: PHP + Apache"]
        Entry["Точки входа<br/>index.php, history/index.php,<br/>admin/index.php"]
        Controller["Контроллеры<br/>HomeController<br/>AdminController"]
        Models["Модели<br/>User, Challenge, DailyReward,<br/>DailyTask, ActivityHistory,<br/>AdminActions, StreakRewardRules"]
        Views["Представления<br/>home.php, history.php,<br/>admin.php"]
        Connection["app/db.php<br/>mysqli"]
    end

    subgraph Mysql["Контейнер db"]
        Database[("MySQL: daily_rewards")]
    end

    Browser -->|"GET / POST"| Entry
    Entry --> Controller
    Controller -->|"вызывает методы"| Models
    Models --> Connection
    Connection -->|"SQL-запросы"| Database
    Controller -->|"передаёт данные"| Views
    Views -->|"HTML-ответ"| Browser
```

### Назначение компонентов

| Слой / компонент | Файлы | Ответственность |
| --- | --- | --- |
| Точки входа | `index.php`, `history/index.php`, `admin/index.php` | Принимают HTTP-запросы и передают управление контроллерам. |
| **Controller** | `app/controllers/HomeController.php`, `AdminController.php` | Выбирают действия, проверяют запросы и организуют взаимодействие с моделями. Контроллер администратора также обрабатывает вход, сессии и защиту административных запросов. |
| **Model** | `app/models/*.php` | Реализуют операции с челленджами, заданиями, наградами и историей. `StreakRewardRules` вычисляет стрики и награды без обращения к базе. |
| **View** | `app/views/home.php`, `history.php`, `admin.php` | Создают HTML-интерфейс на основе данных, переданных контроллерами. |
| Доступ к данным | `app/db.php` | Подключается к MySQL через `mysqli`, используя переменные окружения. |
| База данных | `database/init.sql` и миграции | Определяет таблицы и ограничения; MySQL хранит постоянные данные. |

> Это разделение соответствует MVC на уровне приложения. Взаимодействие с базой организовано через классы моделей; отдельного ORM в проекте нет.

## 2. Пример обработки ежедневной отметки

1. Пользователь нажимает **«Отметить»** на главной странице. Браузер отправляет `POST /` с `action=complete_challenge`, идентификатором челленджа и CSRF-токеном.
2. `index.php` проверяет CSRF-токен и вызывает `HomeController::completeChallenge()`.
3. Контроллер передаёт действие модели `Challenge::complete()` для демонстрационного пользователя с ID `1`.
4. Модель открывает транзакцию MySQL, блокирует строку пользователя и проверяет выбранный челлендж и отсутствие отметки за текущий день.
5. В `challenge_checkins` сохраняется отметка, а в `challenges` обновляются текущая и лучшая серии.
6. Если это **первая отметка пользователя за день**, в `reward_history` создаётся запись о награде, а баланс и общая серия активности обновляются в `users`. Правила начисления рассчитываются классом `StreakRewardRules`: 10 монет обычно, 60 — в каждый седьмой день серии активности аккаунта.
7. При успехе транзакция подтверждается. Контроллер перенаправляет браузер на главную страницу.

Отметки разных челленджей независимы, но ежедневная награда аккаунта выдаётся не более одного раза за день. Для этого предусмотрены транзакции и уникальные ограничения в базе данных.

## 3. ER-диаграмма базы данных

Диаграмма ниже отражает **восемь таблиц**, объявленных в актуальном `database/init.sql`. Линии показывают связи, реализованные ограничениями внешних ключей (`FOREIGN KEY`).

```mermaid
erDiagram
    USERS {
        int id PK
        varchar challenge_name
        int coins
        int current_streak
        int best_streak
        date last_claim_date
        int active_challenge_id
    }

    CHALLENGES {
        int id PK
        int user_id FK
        varchar title
        int current_streak
        int best_streak
        date last_completed_date
        int preview_streak
        timestamp created_at
    }

    CHALLENGE_CHECKINS {
        int id PK
        int challenge_id FK
        date completion_date
    }

    REWARD_HISTORY {
        int id PK
        int user_id FK
        date reward_date
        int coins_earned
    }

    TASKS {
        int id PK
        varchar title
        varchar description
        int coins_reward
    }

    TASK_COMPLETIONS {
        int id PK
        int user_id FK
        int task_id FK
        date completion_date
        int coins_earned
    }

    DAILY_TASK_SCHEDULE {
        date task_date PK
        int task_id FK
    }

    USER_TASK_OVERRIDES {
        int user_id PK,FK
        date task_date PK
        int task_id FK
    }

    USERS ||--o{ CHALLENGES : owns
    CHALLENGES ||--o{ CHALLENGE_CHECKINS : has
    USERS ||--o{ REWARD_HISTORY : receives
    USERS ||--o{ TASK_COMPLETIONS : completes
    TASKS ||--o{ TASK_COMPLETIONS : assigned
    TASKS ||--o{ DAILY_TASK_SCHEDULE : scheduled
    USERS ||--o{ USER_TASK_OVERRIDES : overrides
    TASKS ||--o{ USER_TASK_OVERRIDES : selected
```

### Назначение таблиц

| Таблица | Что хранит |
| --- | --- |
| `users` | Демонстрационный аккаунт, баланс, общую серию активности и выбранный челлендж. |
| `challenges` | Отдельные привычки и их собственные стрики. |
| `challenge_checkins` | Даты выполнения каждой привычки. |
| `reward_history` | Ежедневные начисления монет за активность. |
| `tasks` | Справочник ежедневных испытаний с названием, описанием и наградой. |
| `task_completions` | Историю выполненных испытаний и выданных за них монет. |
| `daily_task_schedule` | Общее назначенное испытание на каждую дату. |
| `user_task_overrides` | Индивидуальную замену испытания для пользователя на конкретную дату. |

### Ключи и ограничения

- `challenge_checkins`: уникальная пара `(challenge_id, completion_date)` не позволяет повторно отметить одну привычку в течение дня.
- `reward_history`: уникальная пара `(user_id, reward_date)` не допускает двойного начисления ежедневной награды.
- `task_completions`: уникальная пара `(user_id, completion_date)` не допускает второго выполнения испытания в тот же день.
- `daily_task_schedule`: `task_date` является первичным ключом — одно общее испытание на дату.
- `user_task_overrides`: составной первичный ключ `(user_id, task_date)` — не более одной индивидуальной замены на пользователя за день.
- `challenges.user_id` связывает привычку с пользователем; `challenge_checkins.challenge_id` — отметку с привычкой.

**Отдельное замечание:** поле `users.active_challenge_id` логически указывает на выбранный челлендж, однако в текущем SQL-файле **для него не объявлен внешний ключ**. Поэтому на диаграмме это поле показано без обозначения `FK` и без линии физической связи.

## 4. Запуск и безопасность локальной версии

- Настройки MySQL передаются через переменные окружения из локального `.env`, который не публикуется в Git.
- Обычный интерфейс работает с демонстрационным аккаунтом `ID = 1`, без регистрации пользователей.
- Админ-панель расположена по пути `/admin/` и включается только при наличии соответствующих переменных окружения и хеша пароля.
- Для POST-запросов используются CSRF-токены. Администратор авторизуется через отдельную сессию.
- MySQL не публикует порт на хост; контейнер веб-приложения доступен только на `127.0.0.1:8081`.

Проект предназначен для локальной демонстрации и учебного использования, а не для эксплуатации как публичный многопользовательский сервис.

## 5. Исходные файлы

Диаграммы построены по актуальным файлам репозитория: `compose.yaml`, `index.php`, `history/index.php`, `admin/index.php`, `app/controllers/`, `app/models/` и `database/init.sql`. Файлы `database/*.sql` содержат также миграции для более ранних версий базы.

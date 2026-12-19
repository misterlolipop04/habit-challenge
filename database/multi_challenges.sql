-- Habit Challenge: несколько независимых привычек на пользователя.
-- Можно выполнять повторно: данные и история наград не удаляются.
CREATE TABLE IF NOT EXISTS challenges (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    title VARCHAR(50) NOT NULL,
    current_streak INT NOT NULL DEFAULT 0,
    best_streak INT NOT NULL DEFAULT 0,
    last_completed_date DATE DEFAULT NULL,
    preview_streak INT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_challenges_user (user_id),
    CONSTRAINT fk_challenges_user FOREIGN KEY (user_id)
        REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS challenge_checkins (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    challenge_id INT NOT NULL,
    completion_date DATE NOT NULL,
    UNIQUE KEY uniq_challenge_day (challenge_id, completion_date),
    CONSTRAINT fk_checkins_challenge FOREIGN KEY (challenge_id)
        REFERENCES challenges(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- У старой таблицы users нет выбранного челленджа.
-- Проверка через information_schema позволяет повторно запускать миграцию.
SET @has_active_challenge = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'active_challenge_id'
);
SET @add_active_challenge = IF(@has_active_challenge = 0,
    'ALTER TABLE users ADD COLUMN active_challenge_id INT NULL', 'SELECT 1');
PREPARE mig FROM @add_active_challenge;
EXECUTE mig;
DEALLOCATE PREPARE mig;

-- Существующее название становится первым челленджем каждого пользователя.
-- Старые награды не превращаются в фиктивные отметки привычек.
INSERT INTO challenges (user_id, title)
SELECT u.id, COALESCE(NULLIF(TRIM(u.challenge_name), ''), 'Мой челлендж')
FROM users u
WHERE NOT EXISTS (SELECT 1 FROM challenges c WHERE c.user_id = u.id);

UPDATE users u
JOIN (SELECT user_id, MIN(id) AS first_id FROM challenges GROUP BY user_id) c
    ON c.user_id = u.id
SET u.active_challenge_id = c.first_id
WHERE u.active_challenge_id IS NULL;

-- Пересчитываем общую серию по уникальным датам реальных отметок.
-- Повторный запуск сохраняет подтверждённый прогресс; монеты и награды не меняются.
WITH activity_days AS (
    SELECT DISTINCT c.user_id, ci.completion_date
    FROM challenge_checkins ci
    JOIN challenges c ON c.id = ci.challenge_id
),
activity_groups AS (
    SELECT user_id, completion_date,
           TO_DAYS(completion_date) - ROW_NUMBER() OVER (
               PARTITION BY user_id ORDER BY completion_date
           ) AS streak_group
    FROM activity_days
),
streaks AS (
    SELECT user_id, MAX(completion_date) AS last_date, COUNT(*) AS streak_length
    FROM activity_groups
    GROUP BY user_id, streak_group
),
ranked_streaks AS (
    SELECT user_id, last_date, streak_length,
           MAX(streak_length) OVER (PARTITION BY user_id) AS best_streak,
           ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY last_date DESC) AS rn
    FROM streaks
)
UPDATE users u
LEFT JOIN ranked_streaks s ON s.user_id = u.id AND s.rn = 1
SET u.current_streak = COALESCE(s.streak_length, 0),
    u.best_streak = COALESCE(s.best_streak, 0),
    u.last_claim_date = s.last_date;

CREATE DATABASE IF NOT EXISTS nimis;
USE nimis;

-- Users Table (Screen 1: Login)
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Default Demo User (Email: senthilktr@gmail.com | Password: password123)
INSERT INTO users (name, email, password) VALUES 
('Senthilktr', 'senthilktr@gmail.com', '$2y$10$4.aV1c12e1jZzNqPj/r6d.N7tJ2D4rJ4G/R7O9zP.mYyL6K5jH6S2');

-- Projects Table (Screens 9 & 10)
CREATE TABLE IF NOT EXISTS projects (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    name VARCHAR(255) NOT NULL,
    workspace_name VARCHAR(100) DEFAULT 'My Projects',
    is_workspace TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Insert Initial Projects
INSERT INTO projects (user_id, name, workspace_name, is_workspace) VALUES 
(1, 'Inbox', 'Personal', 0),
(1, 'Getting Started 🖐', 'My Projects', 0),
(1, 'Team Setup Guide', 'lingam', 1);

-- Tasks Table (Screens 2, 4, 5, 6)
CREATE TABLE IF NOT EXISTS tasks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    project_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    description TEXT,
    due_date DATE NULL,
    priority INT DEFAULT 4,
    comment_count INT DEFAULT 0,
    is_completed TINYINT(1) DEFAULT 0,
    completed_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
);

-- Insert Sample Tasks matching screenshots
INSERT INTO tasks (user_id, project_id, title, description, due_date, priority, comment_count) VALUES 
(1, 2, 'For you: Switching to Todoist (Watch) 🎬', '', CURDATE(), 1, 1),
(1, 2, 'Todoist on mobile (Watch | Download)', 'You are 7x more likely to complete your tasks when you download Todoist on 2+ devices!', CURDATE(), 2, 1),
(1, 1, 'sql work', '', CURDATE(), 4, 0),
(1, 1, 'create the portfolio', '', CURDATE(), 3, 1),
(1, 2, 'All about tasks (Watch)', '', DATE_ADD(CURDATE(), INTERVAL 1 DAY), 2, 1);
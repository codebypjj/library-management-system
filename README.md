# Library Management System

A web-based Library Management System built with PHP and MySQL. It
provides a platform for managing library books, borrowing requests, book
issuance, and returns.

## Features

### Student

- Register and log in to an account.
- Browse and search the book catalog.
- Submit borrowing requests.
- View borrowing request statuses.
- View borrowing history.

### Administrator

- View the library dashboard.
- Manage books and categories.
- View registered users.
- Review borrowing requests.
- Approve or reject borrowing requests.
- Issue approved books.
- Process book returns.
- Monitor book availability and borrowing records.

## Technologies Used

- PHP
- MySQL
- HTML
- CSS
- JavaScript
- XAMPP (local development environment)

## Requirements

- XAMPP
- PHP
- MySQL
- A web browser

## Installation

1.  Clone the repository:

    ```bash
    git clone https://github.com/codebypjj/library-management-system.git
    ```

2.  Place the project folder inside your XAMPP `htdocs` directory.

3.  Start Apache and MySQL from the XAMPP Control Panel.

4.  Open phpMyAdmin at `http://localhost/phpmyadmin`.

5.  Create a database named `library_db`.

6.  Import the SQL files from the `database` directory in this order:
    1.  `schema.sql`
    2.  `02_transactions.sql`
    3.  `03_system.sql`
    4.  `seed.sql`

7.  Update the project's database connection settings to match your
    local MySQL configuration.

8.  Open the application at:

    `http://localhost/library-management-system/login.php`

## Demo Accounts

The seed file includes the following sample accounts. All demo accounts
use the password `password`.

Role Email

---

Administrator `admin@library.test`
Student `alex.santos@library.test`
Student `jamie.reyes@library.test`
Student `taylor.cruz@library.test`

These credentials are intended for local demonstration and testing only.
Do not use them for a public deployment.

## Database Structure

The database contains the following tables:

- `users`
- `categories`
- `books`
- `borrow_requests`
- `borrowings`
- `returns`
- `reservations`
- `fines`
- `appointments`
- `activity_logs`
- `system_settings`
- `pages`

## Project Structure

```text
library-management-system/
├── admin/
├── assets/
├── config/
├── database/
│   ├── schema.sql
│   ├── 02_transactions.sql
│   ├── 03_system.sql
│   └── seed.sql
├── includes/
├── student/
├── index.php
├── login.php
├── logout.php
├── register.php
└── README.md
```

## Author

**Patrick James Villamayor**

GitHub: [@codebypjj](https://github.com/codebypjj)

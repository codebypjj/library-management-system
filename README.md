# Library Management System

A web-based Library Management System built with PHP and MySQL. It provides a platform for managing library books, borrowing requests, book issuance, returns, reservations, fines, and appointments.

## Features

### Student

- Register and log in to an account.
- Browse and search the book catalog.
- Submit borrowing requests.
- View borrowing request statuses.
- View borrowing history.
- View reservations and appointments (where implemented).

### Administrator

- View the library dashboard.
- Manage books and categories.
- View registered users.
- Review borrowing requests.
- Approve or reject borrowing requests.
- Issue approved books.
- Process book returns.
- Manage fines, including manual fine issuance, payment, and waiving.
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

1. Clone the repository:

   ```bash
   git clone https://github.com/codebypjj/library-management-system.git
   ```

2. Place the project folder inside your XAMPP `htdocs` directory.

3. Start Apache and MySQL from the XAMPP Control Panel.

4. Open phpMyAdmin at `http://localhost/phpmyadmin`.

5. Create a database named `library_db`.

6. Import the SQL files from the `database` directory in this order:
   1. `schema.sql`
   2. `02_transactions.sql`
   3. `03_system.sql`
   4. `seed.sql`
   5. `seed_v1.sql` (additional demo and testing data)

7. Update the project's database connection settings to match your local MySQL configuration.

8. Open the application at:

   `http://localhost/library-management-system/login.php`

## Demo Accounts

The original seed file includes the following sample accounts:

| Role          | Email                      |
| ------------- | -------------------------- |
| Administrator | `admin@library.test`       |
| Student       | `alex.santos@library.test` |
| Student       | `jamie.reyes@library.test` |
| Student       | `taylor.cruz@library.test` |

The additional `seed_v1.sql` file provides 10 more demo student accounts:

- `demo.student04@library.test`
- `demo.student05@library.test`
- `demo.student06@library.test`
- `demo.student07@library.test`
- `demo.student08@library.test`
- `demo.student09@library.test`
- `demo.student10@library.test`
- `demo.student11@library.test`
- `demo.student12@library.test`
- `demo.student13@library.test`

Demo accounts are provided for local testing and demonstration purposes. Refer to the database seed files for the sample account data. These accounts should not be used in a public production deployment.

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
│   ├── seed.sql
│   └── seed_v1.sql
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

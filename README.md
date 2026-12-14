# Library Management System

A web-based Library Management System built with PHP and MySQL. It provides student and administrator portals for managing the library catalog, borrowing workflows, returns, reservations, fines, and appointment requests.

## Features

### Student Portal

- Register and log in to an account.
- Browse and search the book catalog.
- Submit borrowing requests and view their statuses.
- View borrowing history and current borrowing records.
- View personal fines, including outstanding and paid fines.
- View reservation records.
- Request library appointments by selecting a date, time, and purpose.
- View appointment history, request status, and administrator remarks.
- Cancel pending appointment requests.

### Administrator Portal

- View the library dashboard.
- Manage books and categories.
- View registered users.
- Review, approve, or reject borrowing requests.
- Issue approved books and process returns.
- Monitor book availability and borrowing records.
- Issue fines manually for eligible borrowing records.
- Mark fines as paid after receiving in-person payment, or waive unpaid fines with a reason.
- View and manage student appointment requests.
- Search and filter appointments by student, date, and status.
- Approve or reject pending appointments and provide remarks.
- Check for scheduling conflicts before approving an appointment.
- Mark approved appointments as completed.

### Appointment Scheduling Rules

The current appointment request form uses these demo scheduling rules:

- Monday to Friday.
- Available time range: 8:00 AM to 5:00 PM.
- Appointment duration: 30 to 60 minutes.
- Requests must be submitted at least one day in advance.
- Pending requests may overlap; the administrator checks for conflicts before approval.

These are application demo rules and should be adjusted if the library has a different official schedule.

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
   5. `seed_v1.sql` (optional additional demo and testing data)

7. Configure the database connection for your local MySQL environment. Keep environment-specific database credentials in the appropriate local configuration file; do not commit production credentials.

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

Demo accounts are provided for local testing and demonstration purposes. Do not use demo accounts in a public production deployment.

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

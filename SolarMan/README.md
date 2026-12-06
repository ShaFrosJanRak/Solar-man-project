# SolarMan Project

**East West University – CSE 412 | Group 6**

## Project Overview

SolarMan is a web-based solar energy management system designed to help customers explore solar products, calculate solar power requirements, place orders, request technician assessments, and manage solar installation services.

The system provides separate dashboards for customers, administrators, and technicians to manage their activities efficiently.

## Main Features

### Customer (User)
- User registration, login, and logout
- Personal profile management
- Browse solar products
- Solar power requirement calculator
- Shopping cart and order placement
- Order and payment management
- Request solar installation assessments
- View assessment results and reviews
- Request installation services
- Track installation status
- Submit reviews and feedback

### Administrator
- Admin dashboard and overview
- Manage users and technicians
- Manage solar products
- Manage customer orders
- Manage payments
- Review customer assessment requests
- Assign technicians to installation jobs
- Manage installation statuses
- Place installations on hold or cancel them with reasons
- Monitor completed and cancelled installations

### Technician
- Technician dashboard
- Personal profile management
- View assigned installation jobs
- Update installation progress
- Mark installations as completed
- View assessment assignments
- Manage assigned work and related activities

## Installation Status Workflow

The system uses the following installation statuses:

1. **Pending** – Waiting for technician assignment.
2. **Assigned** – A technician has been assigned.
3. **In Progress** – Installation work has started.
4. **On Hold** – Installation has been temporarily paused by the administrator.
5. **Completed** – Installation work has been completed.
6. **Cancelled** – Installation has been cancelled by the administrator.

## Technologies Used

- PHP
- MySQL
- HTML5
- CSS3
- JavaScript
- XAMPP
- Bootstrap (if used in the project)

## Project Setup

1. Install XAMPP.
2. Copy the SolarMan project folder into the `htdocs` directory.
3. Start Apache and MySQL from the XAMPP Control Panel.
4. Open phpMyAdmin.
5. Create the project database.
6. Import the project's SQL database file.
7. Configure the database connection in `includes/db.php`.
8. Open the project in your browser:

   `http://localhost/SolarMan/`

## Project Team

**University:** East West University  
**Course:** CSE 412  
**Group:** 6


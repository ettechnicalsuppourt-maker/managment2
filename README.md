# Engineering Tracks – Shift Management & Daily Tasks Dashboard

A full-stack **React + TypeScript (Vite)** and **Laravel (PHP 8.4 + Sanctum)** web application for managing daily operational checklists across Engineering Tracks' three work shifts, generating formatted Arabic WhatsApp reports, and managing users, shifts, tasks, and analytics from a protected Admin Dashboard.

## Architecture

- **Frontend (`frontend/`)**: React 19, TypeScript, Vite, Tailwind CSS v4, Lucide React, React Router v7, Arabic-first RTL layout with Cairo typography and Navy Blue corporate branding.
- **Backend (`backend/`)**: Laravel 13 REST API, Laravel Sanctum token authentication, Eloquent ORM, RBAC middleware (`active`, `admin`), operational date service for Night Shift, immutable Arabic shift report generator, and Excel-compatible UTF-8 BOM CSV export.
- **Database**: SQLite pre-configured out of the box (`backend/database/database.sqlite`), with standard Laravel migrations compatible with PostgreSQL or MySQL via `backend/.env`.

## Pre-Seeded Accounts

| Role | Username | Email | Password | Assigned Shift |
| :--- | :--- | :--- | :--- | :--- |
| **System Admin** | `admin` | `admin@engineeringtracks.com` | `Admin@123` | All Shifts |
| **Team Leader** | `morning_lead` | `morning@engineeringtracks.com` | `Shift@123` | الشيفت الصباحي (08:00 AM – 04:00 PM) |
| **Team Leader** | `evening_lead` | `evening@engineeringtracks.com` | `Shift@123` | الشيفت المسائي (04:00 PM – 10:00 PM) |
| **Team Leader** | `night_lead` | `night@engineeringtracks.com` | `Shift@123` | الشيفت الليلي (12:00 AM – 08:00 AM) |

## Running Locally

### 1. Start Laravel API (Port 8000)

```powershell
cd backend
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

### 2. Start React + TypeScript Frontend (Port 5173)

```powershell
cd frontend
npm install
npm run dev
```

Open `http://127.0.0.1:5173` in your browser. Vite automatically proxies `/api/*` requests to `http://127.0.0.1:8000`.

### 3. Run Automated Tests

```powershell
cd backend
php artisan test
```

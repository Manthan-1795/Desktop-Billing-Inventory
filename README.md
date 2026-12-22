# Desktop Billing & Inventory Management System

Offline-first Windows desktop application built with React 19, Vite, Tailwind CSS 4, Electron, PHP 8.4, Composer, and MySQL 8.4.

## Project Structure

- `electron/` — Electron main and preload processes
- `frontend/` — React 19 + Vite + Tailwind CSS 4 UI
- `backend/` — PHP 8.4 + Composer REST API
- `database/` — Database migrations and schema scripts (Phase 3+)
- `scripts/` — Development and build orchestration scripts
- `docs/` — Architecture and setup documentation

## Prerequisites

- Node.js (Active LTS) & npm
- PHP 8.4 with `PDO`, `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `curl`, `gd`, `intl`, `zip`
- Composer
- MySQL 8.4 Server running locally on `127.0.0.1:3306`

## Local Configuration

Copy `backend/.env.example` to `backend/.env` and set your local MySQL credentials (never commit `backend/.env`).

## Development Commands

- `npm run dev` — Start Vite frontend (`127.0.0.1:5173`), PHP backend (`127.0.0.1:8080`), and Electron desktop app
- `npm run dev:frontend` — Start only Vite dev server
- `npm run dev:backend` — Start only PHP built-in API server on `127.0.0.1:8080`
- `npm run dev:electron` — Start only Electron (expects Vite on `127.0.0.1:5173`)
- `npm run build` — Build production frontend bundle (`frontend/dist/`)

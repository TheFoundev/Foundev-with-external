-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1:3306
-- Generation Time: Nov 19, 2026 at 08:30 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.4.8

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `foundev_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `admin_login_attempts`
--

CREATE TABLE `admin_login_attempts` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `email` varchar(254) NOT NULL,
  `ip_address` varchar(45) NOT NULL DEFAULT '',
  `was_successful` tinyint(1) NOT NULL DEFAULT 0,
  `attempted_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `email_verifications`
--

CREATE TABLE `email_verifications` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `otp_hash` varchar(255) NOT NULL,
  `expires_at` datetime NOT NULL,
  `last_sent_at` datetime NOT NULL DEFAULT current_timestamp(),
  `attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `institute_admins`
--

CREATE TABLE `institute_admins` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `application_id` bigint(20) UNSIGNED NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `email` varchar(254) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `account_status` enum('active','suspended') NOT NULL DEFAULT 'active',
  `last_login_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `institute_admin_invitations`
--

CREATE TABLE `institute_admin_invitations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `application_id` bigint(20) UNSIGNED NOT NULL,
  `email` varchar(254) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `institute_applications`
--

CREATE TABLE `institute_applications` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `application_number` varchar(30) NOT NULL,
  `applicant_user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `institution_type` varchar(60) NOT NULL,
  `official_name` varchar(200) NOT NULL,
  `display_name` varchar(150) DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `registration_number` varchar(120) NOT NULL,
  `country` varchar(100) NOT NULL DEFAULT 'India',
  `state_region` varchar(100) NOT NULL,
  `city` varchar(100) NOT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `address` text NOT NULL,
  `representative_name` varchar(150) NOT NULL,
  `representative_designation` varchar(100) NOT NULL,
  `official_email` varchar(254) NOT NULL,
  `official_phone` varchar(30) NOT NULL,
  `estimated_student_count` varchar(40) DEFAULT NULL,
  `estimated_mentor_count` varchar(40) DEFAULT NULL,
  `department_summary` text DEFAULT NULL,
  `email_verified_at` datetime DEFAULT NULL,
  `status` enum('draft','submitted','under_review','changes_requested','approved','rejected') NOT NULL DEFAULT 'draft',
  `review_notes` text DEFAULT NULL,
  `submitted_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `institute_email_verifications`
--

CREATE TABLE `institute_email_verifications` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `email` varchar(254) NOT NULL,
  `otp_hash` varchar(255) NOT NULL,
  `expires_at` datetime NOT NULL,
  `last_sent_at` datetime NOT NULL,
  `attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `verified_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `institute_project_access`
--

CREATE TABLE `institute_project_access` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `project_id` bigint(20) UNSIGNED NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `assigned_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `access_starts_at` datetime DEFAULT NULL,
  `access_expires_at` datetime DEFAULT NULL,
  `source_bulk_order_id` bigint(20) UNSIGNED DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `institute_students`
--

CREATE TABLE `institute_students` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `student_code` varchar(30) DEFAULT NULL,
  `username` varchar(50) DEFAULT NULL,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `full_name` varchar(120) NOT NULL,
  `email` varchar(254) NOT NULL,
  `roll_number` varchar(60) DEFAULT NULL,
  `course` varchar(120) NOT NULL,
  `batch_number` varchar(60) DEFAULT NULL,
  `academic_year` tinyint(3) UNSIGNED DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `email_verified_at` datetime DEFAULT NULL,
  `account_status` enum('pending','active','suspended','disabled') NOT NULL DEFAULT 'active',
  `terms_accepted_at` datetime DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `institute_student_registrations`
--

CREATE TABLE `institute_student_registrations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `registration_token` char(64) NOT NULL,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `full_name` varchar(120) NOT NULL,
  `email` varchar(254) NOT NULL,
  `roll_number` varchar(60) DEFAULT NULL,
  `course` varchar(120) NOT NULL,
  `batch_number` varchar(60) DEFAULT NULL,
  `academic_year` tinyint(3) UNSIGNED DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `otp_hash` varchar(255) NOT NULL,
  `otp_expires_at` datetime NOT NULL,
  `otp_last_sent_at` datetime NOT NULL DEFAULT current_timestamp(),
  `otp_attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `terms_accepted_at` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `learning_content_packages`
--

CREATE TABLE `learning_content_packages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `catalogue_project_id` bigint(20) UNSIGNED NOT NULL,
  `version_number` int(10) UNSIGNED NOT NULL DEFAULT 1,
  `original_filename` varchar(255) NOT NULL,
  `storage_path` varchar(500) DEFAULT NULL,
  `status` enum('uploaded','validating','validation_failed','validated','in_review','approved','published','rejected','archived') NOT NULL DEFAULT 'uploaded',
  `manifest_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`manifest_json`)),
  `validation_report_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`validation_report_json`)),
  `review_notes` text DEFAULT NULL,
  `uploaded_by_admin_id` bigint(20) UNSIGNED DEFAULT NULL,
  `reviewed_by_admin_id` bigint(20) UNSIGNED DEFAULT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `projects`
--

CREATE TABLE `projects` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text NOT NULL,
  `input_type` enum('idea','readme','code') NOT NULL,
  `project_type` varchar(100) DEFAULT NULL,
  `skill_level` varchar(30) DEFAULT NULL,
  `deadline` date DEFAULT NULL,
  `team_size` varchar(40) DEFAULT NULL,
  `environment` varchar(60) DEFAULT NULL,
  `purpose` varchar(60) DEFAULT NULL,
  `status` enum('draft','analyzed','ready_to_build','building','completed','archived') NOT NULL DEFAULT 'draft',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `project_ai_analyses`
--

CREATE TABLE `project_ai_analyses` (
  `project_id` bigint(20) UNSIGNED NOT NULL,
  `analysis_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`analysis_json`)),
  `model` varchar(100) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `project_bulk_purchase_orders`
--

CREATE TABLE `project_bulk_purchase_orders` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_reference` varchar(64) NOT NULL,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `purchaser_type` varchar(30) NOT NULL DEFAULT 'institution',
  `pricing_mode` varchar(40) NOT NULL DEFAULT 'partner_institution',
  `project_count` smallint(5) UNSIGNED NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'INR',
  `cashfree_order_id` varchar(100) DEFAULT NULL,
  `payment_status` varchar(30) NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `payment_verified_at` datetime DEFAULT NULL,
  `cashfree_payment_id` varchar(128) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `project_bulk_purchase_order_items`
--

CREATE TABLE `project_bulk_purchase_order_items` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `bulk_order_id` bigint(20) UNSIGNED NOT NULL,
  `project_id` bigint(20) UNSIGNED NOT NULL,
  `project_title_snapshot` varchar(255) NOT NULL,
  `pricing_id` bigint(20) UNSIGNED NOT NULL,
  `unit_price` decimal(12,2) NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'INR',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `project_catalogue`
--

CREATE TABLE `project_catalogue` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text NOT NULL,
  `domain` varchar(80) NOT NULL,
  `project_type` enum('mini','major') DEFAULT NULL,
  `difficulty_level` enum('beginner','intermediate','advanced') DEFAULT NULL,
  `technologies` text DEFAULT NULL,
  `external_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `university_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `status` enum('draft','published') NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `package_path` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `project_pricing`
--

CREATE TABLE `project_pricing` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `project_id` bigint(20) UNSIGNED NOT NULL,
  `customer_type` enum('individual','external_institution','partner_institution') NOT NULL,
  `price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` char(3) NOT NULL DEFAULT 'INR',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `project_pricing_tiers`
--

CREATE TABLE `project_pricing_tiers` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `pricing_id` bigint(20) UNSIGNED NOT NULL,
  `team_size` tinyint(3) UNSIGNED NOT NULL,
  `price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` char(3) NOT NULL DEFAULT 'INR',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ;

-- --------------------------------------------------------

--
-- Table structure for table `project_purchase_orders`
--

CREATE TABLE `project_purchase_orders` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `order_reference` varchar(64) NOT NULL,
  `cashfree_order_id` varchar(128) DEFAULT NULL,
  `cashfree_payment_id` varchar(128) DEFAULT NULL,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `project_id` bigint(20) UNSIGNED NOT NULL,
  `team_size` tinyint(3) UNSIGNED NOT NULL DEFAULT 3,
  `customer_type` enum('individual','external_institution','partner_institution') NOT NULL DEFAULT 'individual',
  `pricing_id` bigint(20) UNSIGNED DEFAULT NULL,
  `pricing_tier_id` bigint(20) UNSIGNED DEFAULT NULL,
  `team_name` varchar(150) DEFAULT NULL,
  `amount` decimal(12,2) NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'INR',
  `payment_status` enum('pending','paid','failed','cancelled','expired','refunded') NOT NULL DEFAULT 'pending',
  `access_starts_at` datetime DEFAULT NULL,
  `access_expires_at` datetime DEFAULT NULL,
  `cashfree_payment_method` varchar(60) DEFAULT NULL,
  `payment_verified_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `project_purchase_order_members`
--

CREATE TABLE `project_purchase_order_members` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `purchase_order_id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL,
  `username_snapshot` varchar(50) NOT NULL,
  `member_position` tinyint(3) UNSIGNED NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `project_purchase_webhook_events`
--

CREATE TABLE `project_purchase_webhook_events` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `event_key` varchar(191) NOT NULL,
  `cashfree_order_id` varchar(128) DEFAULT NULL,
  `event_type` varchar(100) NOT NULL,
  `processing_status` enum('received','processed','failed') NOT NULL DEFAULT 'received',
  `received_at` datetime NOT NULL DEFAULT current_timestamp(),
  `processed_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `student_teams`
--

CREATE TABLE `student_teams` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `leader_student_id` bigint(20) UNSIGNED NOT NULL,
  `team_name` varchar(80) NOT NULL,
  `team_status` enum('active','dissolved') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `student_team_invitations`
--

CREATE TABLE `student_team_invitations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `team_id` bigint(20) UNSIGNED NOT NULL,
  `inviter_student_id` bigint(20) UNSIGNED NOT NULL,
  `invitee_student_id` bigint(20) UNSIGNED NOT NULL,
  `invitation_status` enum('pending','accepted','declined','cancelled','expired') NOT NULL DEFAULT 'pending',
  `responded_at` datetime DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `student_team_join_requests`
--

CREATE TABLE `student_team_join_requests` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `team_id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL,
  `request_status` enum('pending','accepted','rejected','cancelled') NOT NULL DEFAULT 'pending',
  `responded_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `student_team_members`
--

CREATE TABLE `student_team_members` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `team_id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL,
  `member_role` enum('leader','member') NOT NULL DEFAULT 'member',
  `membership_status` enum('active','left','removed') NOT NULL DEFAULT 'active',
  `joined_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `left_at` datetime DEFAULT NULL,
  `active_student_id` bigint(20) UNSIGNED GENERATED ALWAYS AS (case when `membership_status` = 'active' then `student_id` else NULL end) STORED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `student_team_project_access`
--

CREATE TABLE `student_team_project_access` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `team_id` bigint(20) UNSIGNED NOT NULL,
  `project_id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL,
  `purchase_order_id` bigint(20) UNSIGNED DEFAULT NULL,
  `granted_by_student_id` bigint(20) UNSIGNED NOT NULL,
  `access_status` enum('pending','active','revoked','expired') NOT NULL DEFAULT 'pending',
  `amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` char(3) NOT NULL DEFAULT 'INR',
  `paid_at` datetime DEFAULT NULL,
  `access_expires_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `super_admins`
--

CREATE TABLE `super_admins` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `email` varchar(254) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `account_status` enum('active','disabled') NOT NULL DEFAULT 'active',
  `last_login_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `super_admins`
--

INSERT INTO `super_admins` (`id`, `full_name`, `email`, `password_hash`, `account_status`, `last_login_at`, `created_at`, `updated_at`) VALUES
(1, 'Main Admin', 'thefoundev@gmail.com', '$2y$10$ZGOTy6MLxOnu0fdBlNIZOuI3TahaQCaQvRYy.UqNc7cAZ/omhd/Hq', 'active', '2026-11-13 11:23:09', '2026-10-19 10:53:18', '2026-11-13 05:53:09');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `full_name` varchar(100) NOT NULL,
  `email` varchar(254) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `account_status` enum('pending','active','suspended','disabled') NOT NULL DEFAULT 'pending',
  `email_verified_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `google_id` varchar(255) DEFAULT NULL,
  `github_id` varchar(255) DEFAULT NULL,
  `has_completed_onboarding` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `admin_login_attempts`
--
ALTER TABLE `admin_login_attempts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_admin_attempts_email_time` (`email`,`attempted_at`),
  ADD KEY `idx_admin_attempts_ip_time` (`ip_address`,`attempted_at`);

--
-- Indexes for table `email_verifications`
--
ALTER TABLE `email_verifications`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_email_verifications_user` (`user_id`);

--
-- Indexes for table `institute_admins`
--
ALTER TABLE `institute_admins`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_institute_admin_application` (`application_id`),
  ADD UNIQUE KEY `uq_institute_admin_email` (`email`),
  ADD KEY `idx_institute_admin_status` (`account_status`);

--
-- Indexes for table `institute_admin_invitations`
--
ALTER TABLE `institute_admin_invitations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_invitation_token_hash` (`token_hash`),
  ADD KEY `idx_invitation_application` (`application_id`),
  ADD KEY `idx_invitation_email` (`email`),
  ADD KEY `idx_invitation_expiry` (`expires_at`);

--
-- Indexes for table `institute_applications`
--
ALTER TABLE `institute_applications`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_institute_application_number` (`application_number`),
  ADD KEY `idx_institute_application_status` (`status`,`created_at`),
  ADD KEY `idx_institute_application_email` (`official_email`),
  ADD KEY `idx_institute_application_user` (`applicant_user_id`);

--
-- Indexes for table `institute_email_verifications`
--
ALTER TABLE `institute_email_verifications`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_institute_verification_email` (`email`),
  ADD KEY `idx_institute_verification_expiry` (`expires_at`);

--
-- Indexes for table `institute_project_access`
--
ALTER TABLE `institute_project_access`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_institute_project` (`institution_id`,`project_id`),
  ADD KEY `idx_institute_access` (`institution_id`,`is_active`),
  ADD KEY `idx_project_access` (`project_id`,`is_active`);

--
-- Indexes for table `institute_students`
--
ALTER TABLE `institute_students`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_institute_students_email` (`email`),
  ADD UNIQUE KEY `uq_institute_student_roll` (`institution_id`,`roll_number`),
  ADD UNIQUE KEY `uq_institute_students_code` (`student_code`),
  ADD UNIQUE KEY `unique_institute_student_username` (`username`),
  ADD KEY `idx_institute_students_institution` (`institution_id`),
  ADD KEY `idx_institute_students_status` (`account_status`);

--
-- Indexes for table `institute_student_registrations`
--
ALTER TABLE `institute_student_registrations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_student_registration_token` (`registration_token`),
  ADD UNIQUE KEY `uq_student_registration_email` (`email`),
  ADD KEY `idx_student_registration_expiry` (`otp_expires_at`),
  ADD KEY `idx_student_registration_institution` (`institution_id`);

--
-- Indexes for table `learning_content_packages`
--
ALTER TABLE `learning_content_packages`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_learning_package_version` (`catalogue_project_id`,`version_number`),
  ADD KEY `idx_learning_package_status` (`status`),
  ADD KEY `idx_learning_package_project_status` (`catalogue_project_id`,`status`);

--
-- Indexes for table `projects`
--
ALTER TABLE `projects`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_projects_user_updated` (`user_id`,`updated_at`);

--
-- Indexes for table `project_ai_analyses`
--
ALTER TABLE `project_ai_analyses`
  ADD PRIMARY KEY (`project_id`);

--
-- Indexes for table `project_bulk_purchase_orders`
--
ALTER TABLE `project_bulk_purchase_orders`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_bulk_order_reference` (`order_reference`),
  ADD UNIQUE KEY `uq_bulk_cashfree_order_id` (`cashfree_order_id`),
  ADD KEY `idx_bulk_institution_status` (`institution_id`,`payment_status`),
  ADD KEY `idx_bulk_created_at` (`created_at`);

--
-- Indexes for table `project_bulk_purchase_order_items`
--
ALTER TABLE `project_bulk_purchase_order_items`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_bulk_order_project` (`bulk_order_id`,`project_id`),
  ADD KEY `idx_bulk_item_project` (`project_id`),
  ADD KEY `idx_bulk_item_pricing` (`pricing_id`);

--
-- Indexes for table `project_catalogue`
--
ALTER TABLE `project_catalogue`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_catalogue_status` (`status`),
  ADD KEY `idx_catalogue_domain` (`domain`),
  ADD KEY `idx_catalogue_type` (`project_type`);

--
-- Indexes for table `project_pricing`
--
ALTER TABLE `project_pricing`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_project_customer` (`project_id`,`customer_type`),
  ADD KEY `idx_project_pricing_active` (`is_active`);

--
-- Indexes for table `project_pricing_tiers`
--
ALTER TABLE `project_pricing_tiers`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_pricing_team_size` (`pricing_id`,`team_size`),
  ADD KEY `idx_pricing_tiers_active` (`is_active`);

--
-- Indexes for table `project_purchase_orders`
--
ALTER TABLE `project_purchase_orders`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `order_reference` (`order_reference`),
  ADD UNIQUE KEY `cashfree_order_id` (`cashfree_order_id`),
  ADD KEY `idx_purchase_institution` (`institution_id`),
  ADD KEY `idx_purchase_project` (`project_id`),
  ADD KEY `idx_purchase_status` (`payment_status`),
  ADD KEY `idx_purchase_expiry` (`access_expires_at`),
  ADD KEY `idx_purchase_created` (`created_at`);

--
-- Indexes for table `project_purchase_order_members`
--
ALTER TABLE `project_purchase_order_members`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_order_student` (`purchase_order_id`,`student_id`),
  ADD UNIQUE KEY `unique_order_member_position` (`purchase_order_id`,`member_position`),
  ADD KEY `idx_purchase_member_student` (`student_id`);

--
-- Indexes for table `project_purchase_webhook_events`
--
ALTER TABLE `project_purchase_webhook_events`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `event_key` (`event_key`),
  ADD KEY `idx_webhook_order` (`cashfree_order_id`),
  ADD KEY `idx_webhook_status` (`processing_status`);

--
-- Indexes for table `student_teams`
--
ALTER TABLE `student_teams`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_student_team_leader` (`leader_student_id`),
  ADD KEY `idx_student_teams_institution` (`institution_id`);

--
-- Indexes for table `student_team_invitations`
--
ALTER TABLE `student_team_invitations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_team_invitation_pair` (`team_id`,`invitee_student_id`),
  ADD KEY `idx_team_invitation_recipient` (`invitee_student_id`,`invitation_status`),
  ADD KEY `idx_team_invitation_sender` (`inviter_student_id`);

--
-- Indexes for table `student_team_join_requests`
--
ALTER TABLE `student_team_join_requests`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_team_join_request` (`team_id`,`student_id`),
  ADD KEY `idx_join_request_student` (`student_id`,`request_status`),
  ADD KEY `idx_join_request_team` (`team_id`,`request_status`);

--
-- Indexes for table `student_team_members`
--
ALTER TABLE `student_team_members`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_team_student` (`team_id`,`student_id`),
  ADD UNIQUE KEY `uq_active_team_student` (`active_student_id`),
  ADD KEY `idx_team_members_team_status` (`team_id`,`membership_status`),
  ADD KEY `idx_team_members_student` (`student_id`);

--
-- Indexes for table `student_team_project_access`
--
ALTER TABLE `student_team_project_access`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_team_project_student` (`team_id`,`project_id`,`student_id`),
  ADD KEY `idx_team_project_access_student` (`student_id`,`access_status`),
  ADD KEY `idx_team_project_access_project` (`project_id`,`access_status`),
  ADD KEY `idx_team_project_access_order` (`purchase_order_id`),
  ADD KEY `fk_team_project_access_leader` (`granted_by_student_id`);

--
-- Indexes for table `super_admins`
--
ALTER TABLE `super_admins`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_super_admins_email` (`email`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_users_email` (`email`),
  ADD UNIQUE KEY `uq_users_google_id` (`google_id`),
  ADD UNIQUE KEY `uq_users_github_id` (`github_id`),
  ADD KEY `idx_users_account_status` (`account_status`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `admin_login_attempts`
--
ALTER TABLE `admin_login_attempts`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `email_verifications`
--
ALTER TABLE `email_verifications`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `institute_admins`
--
ALTER TABLE `institute_admins`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `institute_admin_invitations`
--
ALTER TABLE `institute_admin_invitations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `institute_applications`
--
ALTER TABLE `institute_applications`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `institute_email_verifications`
--
ALTER TABLE `institute_email_verifications`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `institute_project_access`
--
ALTER TABLE `institute_project_access`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `institute_students`
--
ALTER TABLE `institute_students`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `institute_student_registrations`
--
ALTER TABLE `institute_student_registrations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `learning_content_packages`
--
ALTER TABLE `learning_content_packages`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `projects`
--
ALTER TABLE `projects`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `project_bulk_purchase_orders`
--
ALTER TABLE `project_bulk_purchase_orders`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `project_bulk_purchase_order_items`
--
ALTER TABLE `project_bulk_purchase_order_items`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `project_catalogue`
--
ALTER TABLE `project_catalogue`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `project_pricing`
--
ALTER TABLE `project_pricing`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=21;

--
-- AUTO_INCREMENT for table `project_pricing_tiers`
--
ALTER TABLE `project_pricing_tiers`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `project_purchase_orders`
--
ALTER TABLE `project_purchase_orders`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `project_purchase_order_members`
--
ALTER TABLE `project_purchase_order_members`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `project_purchase_webhook_events`
--
ALTER TABLE `project_purchase_webhook_events`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `student_teams`
--
ALTER TABLE `student_teams`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `student_team_invitations`
--
ALTER TABLE `student_team_invitations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `student_team_join_requests`
--
ALTER TABLE `student_team_join_requests`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `student_team_members`
--
ALTER TABLE `student_team_members`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `student_team_project_access`
--
ALTER TABLE `student_team_project_access`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `super_admins`
--
ALTER TABLE `super_admins`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `email_verifications`
--
ALTER TABLE `email_verifications`
  ADD CONSTRAINT `fk_email_verifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `institute_applications`
--
ALTER TABLE `institute_applications`
  ADD CONSTRAINT `fk_institute_application_user` FOREIGN KEY (`applicant_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `institute_project_access`
--
ALTER TABLE `institute_project_access`
  ADD CONSTRAINT `fk_institute_project_access_institution` FOREIGN KEY (`institution_id`) REFERENCES `institute_applications` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_institute_project_access_project` FOREIGN KEY (`project_id`) REFERENCES `project_catalogue` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `institute_students`
--
ALTER TABLE `institute_students`
  ADD CONSTRAINT `fk_institute_students_institution` FOREIGN KEY (`institution_id`) REFERENCES `institute_applications` (`id`) ON UPDATE CASCADE;

--
-- Constraints for table `institute_student_registrations`
--
ALTER TABLE `institute_student_registrations`
  ADD CONSTRAINT `fk_student_registration_institution` FOREIGN KEY (`institution_id`) REFERENCES `institute_applications` (`id`) ON UPDATE CASCADE;

--
-- Constraints for table `learning_content_packages`
--
ALTER TABLE `learning_content_packages`
  ADD CONSTRAINT `fk_learning_package_catalogue` FOREIGN KEY (`catalogue_project_id`) REFERENCES `project_catalogue` (`id`) ON UPDATE CASCADE;

--
-- Constraints for table `projects`
--
ALTER TABLE `projects`
  ADD CONSTRAINT `fk_projects_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `project_ai_analyses`
--
ALTER TABLE `project_ai_analyses`
  ADD CONSTRAINT `fk_project_analysis_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `project_bulk_purchase_order_items`
--
ALTER TABLE `project_bulk_purchase_order_items`
  ADD CONSTRAINT `fk_bulk_item_order` FOREIGN KEY (`bulk_order_id`) REFERENCES `project_bulk_purchase_orders` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `project_pricing`
--
ALTER TABLE `project_pricing`
  ADD CONSTRAINT `fk_project_pricing_catalogue` FOREIGN KEY (`project_id`) REFERENCES `project_catalogue` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `project_pricing_tiers`
--
ALTER TABLE `project_pricing_tiers`
  ADD CONSTRAINT `fk_pricing_tiers_pricing` FOREIGN KEY (`pricing_id`) REFERENCES `project_pricing` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `project_purchase_order_members`
--
ALTER TABLE `project_purchase_order_members`
  ADD CONSTRAINT `fk_purchase_member_order` FOREIGN KEY (`purchase_order_id`) REFERENCES `project_purchase_orders` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_purchase_member_student` FOREIGN KEY (`student_id`) REFERENCES `institute_students` (`id`);

--
-- Constraints for table `student_teams`
--
ALTER TABLE `student_teams`
  ADD CONSTRAINT `fk_student_team_institution` FOREIGN KEY (`institution_id`) REFERENCES `institute_applications` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_student_team_leader` FOREIGN KEY (`leader_student_id`) REFERENCES `institute_students` (`id`);

--
-- Constraints for table `student_team_invitations`
--
ALTER TABLE `student_team_invitations`
  ADD CONSTRAINT `fk_team_invitation_invitee` FOREIGN KEY (`invitee_student_id`) REFERENCES `institute_students` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_team_invitation_inviter` FOREIGN KEY (`inviter_student_id`) REFERENCES `institute_students` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_team_invitation_team` FOREIGN KEY (`team_id`) REFERENCES `student_teams` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `student_team_join_requests`
--
ALTER TABLE `student_team_join_requests`
  ADD CONSTRAINT `fk_team_join_request_student` FOREIGN KEY (`student_id`) REFERENCES `institute_students` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_team_join_request_team` FOREIGN KEY (`team_id`) REFERENCES `student_teams` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `student_team_members`
--
ALTER TABLE `student_team_members`
  ADD CONSTRAINT `fk_team_member_student` FOREIGN KEY (`student_id`) REFERENCES `institute_students` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_team_member_team` FOREIGN KEY (`team_id`) REFERENCES `student_teams` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `student_team_project_access`
--
ALTER TABLE `student_team_project_access`
  ADD CONSTRAINT `fk_team_project_access_leader` FOREIGN KEY (`granted_by_student_id`) REFERENCES `institute_students` (`id`),
  ADD CONSTRAINT `fk_team_project_access_project` FOREIGN KEY (`project_id`) REFERENCES `project_catalogue` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_team_project_access_purchase` FOREIGN KEY (`purchase_order_id`) REFERENCES `project_purchase_orders` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_team_project_access_student` FOREIGN KEY (`student_id`) REFERENCES `institute_students` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_team_project_access_team` FOREIGN KEY (`team_id`) REFERENCES `student_teams` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;

-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Mar 20, 2026 at 03:58 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.0.30

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `hr_system`
--

DELIMITER $$
--
-- Procedures
--
CREATE DEFINER=`root`@`localhost` PROCEDURE `generate_ess_account` (IN `p_employee_id` INT)   BEGIN
    DECLARE v_first_name VARCHAR(100);
    DECLARE v_last_name VARCHAR(100);
    DECLARE v_employee_no VARCHAR(20);
    DECLARE v_username VARCHAR(100);
    DECLARE v_temp_password VARCHAR(20);
    DECLARE v_hashed VARCHAR(255);
    DECLARE v_account_exists INT DEFAULT 0;
    DECLARE v_counter INT DEFAULT 0;
    DECLARE v_base_username VARCHAR(100);

    -- Check if account already exists
    SELECT COUNT(*) INTO v_account_exists FROM employee_accounts WHERE employee_id = p_employee_id;

    IF v_account_exists = 0 THEN
        -- Get employee info
        SELECT first_name, last_name, employee_no
        INTO v_first_name, v_last_name, v_employee_no
        FROM employees WHERE id = p_employee_id;

        -- Generate base username: firstname.lastname (lowercase)
        SET v_base_username = LOWER(CONCAT(
            REPLACE(v_first_name, ' ', ''), '.', REPLACE(v_last_name, ' ', '')
        ));
        SET v_username = v_base_username;

        -- Handle duplicate usernames
        WHILE (SELECT COUNT(*) FROM employee_accounts WHERE username = v_username) > 0 DO
            SET v_counter = v_counter + 1;
            SET v_username = CONCAT(v_base_username, v_counter);
        END WHILE;

        -- Generate temporary password: Welcome@YYYY
        SET v_temp_password = CONCAT('Welcome@', YEAR(CURDATE()));

        -- In production, hash with PASSWORD() or application-side bcrypt
        -- Here we store the temp password as placeholder hash
        SET v_hashed = CONCAT('TEMP_BCRYPT_', v_temp_password);

        -- Insert account
        INSERT INTO employee_accounts (employee_id, username, password, temp_password, must_change_password, role)
        VALUES (p_employee_id, v_username, v_hashed, v_temp_password, 1, 'employee');

        -- Initialize leave balances for current year
        INSERT IGNORE INTO leave_balances (employee_id, leave_type_id, year, total_days, used_days, remaining_days)
        SELECT p_employee_id, id, YEAR(CURDATE()), days_per_year, 0, days_per_year
        FROM leave_types;

        SELECT 'SUCCESS' AS result, v_username AS username, v_temp_password AS temp_password;
    ELSE
        SELECT 'ALREADY_EXISTS' AS result, username AS username, NULL AS temp_password
        FROM employee_accounts WHERE employee_id = p_employee_id;
    END IF;
END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_auto_assign_training` (IN `p_employee_id` INT)   BEGIN
  DECLARE done INT DEFAULT 0;
  DECLARE v_emp_id INT;
  DECLARE v_comp_id INT;
  DECLARE v_gap_id INT;
  DECLARE v_gap_level INT;
  DECLARE v_training_id INT;
  DECLARE v_program_id INT;

  -- Cursor: open gaps not yet auto-assigned
  DECLARE cur_gaps CURSOR FOR
    SELECT g.id, g.employee_id, g.competency_id, g.gap_level
    FROM competency_gap_analysis g
    WHERE g.status = 'open'
      AND g.auto_assigned = 0
      AND (p_employee_id IS NULL OR g.employee_id = p_employee_id);

  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

  OPEN cur_gaps;
  gap_loop: LOOP
    FETCH cur_gaps INTO v_gap_id, v_emp_id, v_comp_id, v_gap_level;
    IF done THEN LEAVE gap_loop; END IF;

    -- Find best matching training_program for this competency
    SELECT ctm.training_id INTO v_training_id
    FROM competency_training_map ctm
    JOIN training_programs tp ON tp.id = ctm.training_id
    WHERE ctm.competency_id = v_comp_id
      AND tp.status IN ('open', 'ongoing')
      AND ctm.training_id IS NOT NULL
    ORDER BY ctm.is_primary DESC, tp.start_date ASC
    LIMIT 1;

    -- Find best matching learning_program
    SELECT lp.id INTO v_program_id
    FROM learning_programs lp
    WHERE lp.competency_id = v_comp_id
      AND lp.is_active = 1
    ORDER BY lp.is_mandatory DESC
    LIMIT 1;

    -- Insert assignment if not already assigned
    IF v_training_id IS NOT NULL THEN
      INSERT IGNORE INTO training_assignments
        (employee_id, training_id, gap_id, competency_id, assigned_by, assignment_type, status, priority, due_date)
      VALUES
        (v_emp_id, v_training_id, v_gap_id, v_comp_id, NULL, 'auto_gap', 'assigned',
          (SELECT priority FROM competency_gap_analysis WHERE id = v_gap_id),
          DATE_ADD(CURDATE(), INTERVAL 30 DAY));

      -- Also push to training_nominations for HR visibility
      INSERT IGNORE INTO training_nominations
        (training_id, employee_id, nominated_by, nomination_type, gap_id, status, created_at)
      VALUES
        (v_training_id, v_emp_id, NULL, 'competency_gap', v_gap_id, 'pending', NOW());
    END IF;

    IF v_program_id IS NOT NULL THEN
      INSERT IGNORE INTO training_assignments
        (employee_id, program_id, gap_id, competency_id, assigned_by, assignment_type, status, priority, due_date)
      VALUES
        (v_emp_id, v_program_id, v_gap_id, v_comp_id, NULL, 'auto_gap', 'assigned',
          (SELECT priority FROM competency_gap_analysis WHERE id = v_gap_id),
          DATE_ADD(CURDATE(), INTERVAL 45 DAY));
    END IF;

    -- Mark gap as auto_assigned
    UPDATE competency_gap_analysis
      SET auto_assigned = 1, status = 'in_training', updated_at = CURRENT_TIMESTAMP
    WHERE id = v_gap_id;

  END LOOP;
  CLOSE cur_gaps;

  SELECT 'Auto-assignment complete.' AS result;
END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_complete_training_update_competency` (IN `p_assignment_id` INT, IN `p_score` DECIMAL(5,2), IN `p_assessed_by` INT)   BEGIN
  DECLARE v_emp_id INT;
  DECLARE v_comp_id INT;
  DECLARE v_training_id INT;
  DECLARE v_program_id INT;
  DECLARE v_gap_id INT;
  DECLARE v_passing_score INT DEFAULT 75;
  DECLARE v_passed TINYINT DEFAULT 0;
  DECLARE v_prev_level VARCHAR(20);
  DECLARE v_new_level VARCHAR(20);
  DECLARE v_target_level VARCHAR(20);

  -- Fetch assignment details
  SELECT
    ta.employee_id, ta.competency_id, ta.training_id, ta.program_id, ta.gap_id
  INTO v_emp_id, v_comp_id, v_training_id, v_program_id, v_gap_id
  FROM training_assignments ta
  WHERE ta.id = p_assignment_id;

  -- Get passing score
  IF v_training_id IS NOT NULL THEN
    SELECT COALESCE(passing_score, 75), COALESCE(competency_level_target, 'intermediate')
    INTO v_passing_score, v_target_level
    FROM training_programs WHERE id = v_training_id;
  ELSEIF v_program_id IS NOT NULL THEN
    SELECT COALESCE(passing_score, 75), COALESCE(target_competency_level, 'intermediate')
    INTO v_passing_score, v_target_level
    FROM learning_programs WHERE id = v_program_id;
  END IF;

  SET v_passed = IF(p_score >= v_passing_score, 1, 0);

  -- Update assignment status
  UPDATE training_assignments
    SET status = IF(v_passed = 1, 'completed', 'failed'),
        score = p_score,
        passed = v_passed,
        completed_at = NOW(),
        updated_at = CURRENT_TIMESTAMP
  WHERE id = p_assignment_id;

  -- Get current competency level
  SELECT COALESCE(current_level, 'not_assessed') INTO v_prev_level
  FROM employee_competencies
  WHERE employee_id = v_emp_id AND competency_id = v_comp_id;

  -- Only update if passed
  IF v_passed = 1 THEN
    SET v_new_level = COALESCE(v_target_level, 'intermediate');

    -- Update employee_competencies
    INSERT INTO employee_competencies
      (employee_id, competency_id, current_level, assessed_by, assessment_date, notes)
    VALUES
      (v_emp_id, v_comp_id, v_new_level, p_assessed_by, CURDATE(), CONCAT('Updated after training ID ', COALESCE(v_training_id, v_program_id)))
    ON DUPLICATE KEY UPDATE
      current_level   = v_new_level,
      assessed_by     = p_assessed_by,
      assessment_date = CURDATE(),
      notes           = CONCAT('Updated after training ID ', COALESCE(v_training_id, v_program_id)),
      updated_at      = CURRENT_TIMESTAMP;

    -- Log the level change
    INSERT INTO competency_level_history
      (employee_id, competency_id, previous_level, new_level, change_reason, training_id, program_id, changed_by, notes)
    VALUES
      (v_emp_id, v_comp_id, COALESCE(v_prev_level, 'not_assessed'), v_new_level,
       'post_training', v_training_id, v_program_id, p_assessed_by,
       CONCAT('Score: ', p_score, '% | Passed: YES'));

    -- Close the related gap
    IF v_gap_id IS NOT NULL THEN
      UPDATE competency_gap_analysis
        SET status = 'closed', resolved_at = NOW(), updated_at = CURRENT_TIMESTAMP
      WHERE id = v_gap_id;
    END IF;

    -- Re-run gap analysis for this employee to refresh remaining gaps
    CALL sp_run_gap_analysis(v_emp_id);
  ELSE
    -- Failed: log attempt but keep gap open
    INSERT INTO competency_level_history
      (employee_id, competency_id, previous_level, new_level, change_reason, training_id, program_id, changed_by, notes)
    VALUES
      (v_emp_id, v_comp_id, COALESCE(v_prev_level, 'not_assessed'), COALESCE(v_prev_level, 'not_assessed'),
       'post_training', v_training_id, v_program_id, p_assessed_by,
       CONCAT('Score: ', p_score, '% | Passed: NO - gap remains open'));

    -- Reset gap for re-assignment
    IF v_gap_id IS NOT NULL THEN
      UPDATE competency_gap_analysis
        SET auto_assigned = 0, status = 'open', updated_at = CURRENT_TIMESTAMP
      WHERE id = v_gap_id;
    END IF;
  END IF;

  -- Save assessment result
  INSERT INTO training_assessment_results
    (assignment_id, employee_id, training_id, program_id, competency_id,
     pre_training_level, post_training_level, score, passing_score, passed,
     assessment_date, assessed_by, competency_updated)
  VALUES
    (p_assignment_id, v_emp_id, v_training_id, v_program_id, v_comp_id,
     COALESCE(v_prev_level, 'not_assessed'),
     IF(v_passed = 1, v_new_level, COALESCE(v_prev_level, 'not_assessed')),
     p_score, v_passing_score, v_passed,
     CURDATE(), p_assessed_by, v_passed);

  SELECT
    IF(v_passed = 1,
      CONCAT('Training completed. Competency updated to: ', v_new_level),
      CONCAT('Training failed with score ', p_score, '%. Gap remains open.')
    ) AS result;
END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_run_gap_analysis` (IN `p_employee_id` INT)   BEGIN
  -- Level numeric mapping: not_assessed=0, beginner=1, intermediate=2, advanced=3
  DECLARE done INT DEFAULT 0;
  DECLARE v_emp_id INT;
  DECLARE v_comp_id INT;
  DECLARE v_req_level VARCHAR(20);
  DECLARE v_cur_level VARCHAR(20);
  DECLARE v_req_num INT;
  DECLARE v_cur_num INT;
  DECLARE v_gap INT;

  -- Cursor: all employees × their required competencies
  DECLARE cur CURSOR FOR
    SELECT
      e.id AS emp_id,
      pc.competency_id,
      pc.required_level,
      COALESCE(ec.current_level, 'not_assessed') AS current_level
    FROM employees e
    JOIN job_positions jp ON jp.id = e.job_position_id
    JOIN position_competencies pc ON pc.job_position_id = jp.id
    LEFT JOIN employee_competencies ec
      ON ec.employee_id = e.id AND ec.competency_id = pc.competency_id
    WHERE (p_employee_id IS NULL OR e.id = p_employee_id)
      AND e.status = 'active';

  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

  OPEN cur;
  read_loop: LOOP
    FETCH cur INTO v_emp_id, v_comp_id, v_req_level, v_cur_level;
    IF done THEN LEAVE read_loop; END IF;

    -- Convert levels to numbers
    SET v_req_num = CASE v_req_level
      WHEN 'beginner'     THEN 1
      WHEN 'intermediate' THEN 2
      WHEN 'advanced'     THEN 3
      ELSE 0 END;

    SET v_cur_num = CASE v_cur_level
      WHEN 'beginner'     THEN 1
      WHEN 'intermediate' THEN 2
      WHEN 'advanced'     THEN 3
      ELSE 0 END;

    SET v_gap = v_req_num - v_cur_num;

    IF v_gap > 0 THEN
      -- Insert or update gap record
      INSERT INTO competency_gap_analysis
        (employee_id, competency_id, required_level, current_level, gap_level, analysis_date, status, priority)
      VALUES
        (v_emp_id, v_comp_id, v_req_level, v_cur_level, v_gap, CURDATE(), 'open',
          CASE WHEN v_gap >= 3 THEN 'critical'
               WHEN v_gap = 2 THEN 'high'
               ELSE 'medium' END)
      ON DUPLICATE KEY UPDATE
        required_level  = v_req_level,
        current_level   = v_cur_level,
        gap_level       = v_gap,
        analysis_date   = CURDATE(),
        priority        = CASE WHEN v_gap >= 3 THEN 'critical'
                               WHEN v_gap = 2 THEN 'high'
                               ELSE 'medium' END,
        status = IF(status = 'closed', 'open', status),
        updated_at      = CURRENT_TIMESTAMP;
    ELSE
      -- No gap — close any existing open gap record
      UPDATE competency_gap_analysis
        SET status = 'closed', resolved_at = NOW(), updated_at = CURRENT_TIMESTAMP
      WHERE employee_id = v_emp_id
        AND competency_id = v_comp_id
        AND status IN ('open', 're_assessed');
    END IF;
  END LOOP;
  CLOSE cur;

  SELECT CONCAT('Gap analysis complete for ',
    IFNULL(CAST(p_employee_id AS CHAR), 'ALL employees')) AS result;
END$$

DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `announcements`
--

CREATE TABLE `announcements` (
  `id` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `content` text NOT NULL,
  `category` enum('general','hr_update','policy','event','urgent') DEFAULT 'general',
  `target_audience` enum('all','department','specific') DEFAULT 'all',
  `department_id` int(11) DEFAULT NULL,
  `posted_by` int(11) NOT NULL,
  `is_pinned` tinyint(1) DEFAULT 0,
  `expires_at` date DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `announcements`
--

INSERT INTO `announcements` (`id`, `title`, `content`, `category`, `target_audience`, `department_id`, `posted_by`, `is_pinned`, `expires_at`, `created_at`) VALUES
(1, 'Welcome to the ESS Portal', 'We are excited to launch the Employee Self-Service Portal. You can now manage your attendance, leaves, and more online.', 'general', 'all', NULL, 1, 1, NULL, '2026-03-17 05:46:49'),
(2, 'Payroll Schedule Update', 'Payroll for March 2026 will be released on March 15 and March 30.', 'hr_update', 'all', NULL, 2, 0, NULL, '2026-03-17 05:46:49'),
(3, 'Food Safety Training - Required', 'All Food & Beverage and Kitchen staff must complete the Food Safety training by April 30, 2026.', 'event', 'all', NULL, 2, 0, NULL, '2026-03-17 05:46:49');

-- --------------------------------------------------------

--
-- Table structure for table `applicants`
--

CREATE TABLE `applicants` (
  `id` int(11) NOT NULL,
  `applicant_no` varchar(20) NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `email` varchar(150) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `position_applied` varchar(100) NOT NULL,
  `department_id` int(11) DEFAULT NULL,
  `application_source` enum('portal','email','walk_in') DEFAULT 'portal',
  `resume_filename` varchar(255) DEFAULT NULL,
  `application_date` date NOT NULL,
  `qualifications` text DEFAULT NULL,
  `experience_years` int(11) DEFAULT 0,
  `status` enum('pending','shortlisted','rejected','for_hiring','offer_sent','hired','new_applicant','under_review','archived') DEFAULT 'new_applicant',
  `interview_date` datetime DEFAULT NULL,
  `interview_result` text DEFAULT NULL,
  `interviewer_id` int(11) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `screening_score` decimal(5,2) DEFAULT NULL,
  `ranking_notes` text DEFAULT NULL,
  `interview_attitude` decimal(3,1) DEFAULT NULL,
  `interview_skills` decimal(3,1) DEFAULT NULL,
  `interview_comm` decimal(3,1) DEFAULT NULL,
  `interview_score` decimal(3,1) DEFAULT NULL,
  `interview_notes` text DEFAULT NULL,
  `bg_check_status` enum('pending','passed','failed') DEFAULT NULL,
  `bg_check_date` date DEFAULT NULL,
  `bg_check_notes` text DEFAULT NULL,
  `vacancy_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `offer_letter` text DEFAULT NULL,
  `offer_sent_at` datetime DEFAULT NULL,
  `signed_at` datetime DEFAULT NULL,
  `full_name` varchar(255) DEFAULT NULL,
  `education` text DEFAULT NULL,
  `work_experience` text DEFAULT NULL,
  `application_status` enum('new_applicant','under_review','archived') DEFAULT 'new_applicant',
  `transferred_to_recruitment` tinyint(1) DEFAULT 0,
  `transferred_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `applicants`
--

INSERT INTO `applicants` (`id`, `applicant_no`, `first_name`, `last_name`, `email`, `phone`, `address`, `position_applied`, `department_id`, `application_source`, `resume_filename`, `application_date`, `qualifications`, `experience_years`, `status`, `interview_date`, `interview_result`, `interviewer_id`, `notes`, `screening_score`, `ranking_notes`, `interview_attitude`, `interview_skills`, `interview_comm`, `interview_score`, `interview_notes`, `bg_check_status`, `bg_check_date`, `bg_check_notes`, `vacancy_id`, `created_at`, `updated_at`, `offer_letter`, `offer_sent_at`, `signed_at`, `full_name`, `education`, `work_experience`, `application_status`, `transferred_to_recruitment`, `transferred_at`) VALUES
(1, 'APP-2024-001', 'Maria', 'Santos', 'maria.santos@email.com', '09171234567', NULL, 'Chef', 1, 'portal', NULL, '2024-01-10', NULL, 0, 'shortlisted', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-03-17 05:17:35', '2026-03-17 05:17:35', NULL, NULL, NULL, NULL, NULL, NULL, 'new_applicant', 0, NULL),
(2, 'APP-2024-002', 'Juan', 'Dela Cruz', 'juan.dc@email.com', '09181234567', NULL, 'Waiter', 4, 'walk_in', NULL, '2024-01-12', NULL, 0, 'shortlisted', '2026-03-17 15:44:00', NULL, 2, '\nInterview scheduled: ', 90.00, '', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-03-17 05:17:35', '2026-03-17 07:45:04', NULL, NULL, NULL, NULL, NULL, NULL, 'new_applicant', 0, NULL),
(3, 'APP-2024-003', 'Ana', 'Reyes', 'ana.reyes@email.com', '09191234567', NULL, 'Receptionist', 2, 'email', NULL, '2024-01-15', NULL, 0, 'pending', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-03-17 05:17:35', '2026-03-17 05:17:35', NULL, NULL, NULL, NULL, NULL, NULL, 'new_applicant', 0, NULL),
(4, 'APP-2024-004', 'Carlo', 'Mendoza', 'carlo.m@email.com', '09201234567', NULL, 'Housekeeper', 3, 'portal', NULL, '2024-01-18', NULL, 0, 'rejected', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-03-17 05:17:35', '2026-03-17 05:17:35', NULL, NULL, NULL, NULL, NULL, NULL, 'new_applicant', 0, NULL),
(5, 'APP-2026-238', 'John', 'Doe', 'john.doe@example.com', '09171234567', NULL, 'Software Engineer', NULL, 'portal', NULL, '2026-03-17', NULL, 0, 'pending', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-03-17 07:45:13', '2026-03-17 07:45:13', NULL, NULL, NULL, NULL, NULL, NULL, 'new_applicant', 0, NULL),
(6, 'APP-2026-966', 'Jane', 'Smith', 'jane.smith@example.com', '09181234567', NULL, 'Software Engineer', NULL, 'portal', NULL, '2026-03-17', NULL, 0, 'pending', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-03-17 07:45:13', '2026-03-17 07:45:13', NULL, NULL, NULL, NULL, NULL, NULL, 'new_applicant', 0, NULL),
(7, 'APP-2026-255', 'natad', '', 'natad@gmail.com', '09657896541', NULL, 'Software Engineer', NULL, 'portal', NULL, '2026-03-17', NULL, 0, 'hired', '2026-03-17 12:49:00', NULL, 2, '\nInterview scheduled: ', 85.00, '', 10.0, 10.0, 10.0, 10.0, '', 'passed', '2026-03-17', '', NULL, '2026-03-17 15:47:54', '2026-03-17 15:51:45', 'Dear Candidate,\n\nWe are pleased to offer you the position of Software Engineer at our company. Please review and sign to accept.', '2026-03-17 23:50:02', '2026-03-17 23:51:45', NULL, NULL, NULL, 'under_review', 1, '2026-03-17 23:50:08'),
(8, 'APP-2026-153', 'Nico', 'Gabule', 'nicogabule4@gmail.com', '0932657856', NULL, 'Receptionist', NULL, 'portal', NULL, '2026-03-20', NULL, 0, 'hired', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-03-19 18:16:08', '2026-03-19 18:17:19', NULL, NULL, '2026-03-20 02:17:19', NULL, NULL, NULL, 'under_review', 1, '2026-03-20 02:16:32');

-- --------------------------------------------------------

--
-- Table structure for table `applicant_documents`
--

CREATE TABLE `applicant_documents` (
  `document_id` int(11) NOT NULL,
  `applicant_id` int(11) NOT NULL,
  `resume_file` varchar(255) DEFAULT NULL,
  `cover_letter_file` varchar(255) DEFAULT NULL,
  `uploaded_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `applicant_notes`
--

CREATE TABLE `applicant_notes` (
  `note_id` int(11) NOT NULL,
  `applicant_id` int(11) NOT NULL,
  `note_text` text NOT NULL,
  `created_by` varchar(100) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `attendance`
--

CREATE TABLE `attendance` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `schedule_id` int(11) DEFAULT NULL,
  `attend_date` date NOT NULL,
  `check_in` datetime DEFAULT NULL,
  `check_out` datetime DEFAULT NULL,
  `break_start` datetime DEFAULT NULL,
  `break_end` datetime DEFAULT NULL,
  `work_hours` decimal(6,4) DEFAULT 0.0000,
  `ot_hours` decimal(6,4) DEFAULT 0.0000,
  `late_minutes` int(11) DEFAULT 0,
  `early_out_minutes` int(11) DEFAULT 0,
  `status` enum('present','late','absent','early_out','flagged','on_leave','rest_day') DEFAULT 'present',
  `flagged_reason` text DEFAULT NULL,
  `method` enum('qr','manual','system') DEFAULT 'qr',
  `device_info` varchar(255) DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_notes` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `attendance`
--

INSERT INTO `attendance` (`id`, `employee_id`, `schedule_id`, `attend_date`, `check_in`, `check_out`, `break_start`, `break_end`, `work_hours`, `ot_hours`, `late_minutes`, `early_out_minutes`, `status`, `flagged_reason`, `method`, `device_info`, `reviewed_by`, `reviewed_at`, `review_notes`, `created_at`, `updated_at`) VALUES
(1, 14, NULL, '2026-03-19', '2026-03-19 19:05:09', '2026-03-19 19:11:24', '2026-03-19 19:05:43', '2026-03-19 19:05:48', 0.1028, 0.0000, 0, 0, 'flagged', 'No shift scheduled for today', 'qr', NULL, NULL, NULL, NULL, '2026-03-19 19:05:09', '2026-03-20 02:05:09'),
(2, 18, NULL, '2026-03-19', '2026-03-19 19:22:30', NULL, '2026-03-19 19:27:39', NULL, 0.0000, 0.0000, 0, 0, 'flagged', 'No shift scheduled for today', 'qr', NULL, NULL, NULL, NULL, '2026-03-19 19:22:30', '2026-03-20 02:22:30'),
(13, 18, NULL, '2026-03-20', '2026-03-20 06:19:33', '2026-03-20 06:19:49', '2026-03-20 06:19:38', '2026-03-20 06:19:43', 0.0031, 0.0000, 0, 0, 'flagged', 'No shift scheduled for today', 'manual', NULL, NULL, NULL, NULL, '2026-03-20 06:19:33', '2026-03-20 13:19:33');

-- --------------------------------------------------------

--
-- Table structure for table `attendance_exceptions`
--

CREATE TABLE `attendance_exceptions` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `exception_date` date NOT NULL,
  `exception_type` enum('missing_in','missing_out','incorrect_log','other') DEFAULT 'other',
  `reason` text NOT NULL,
  `requested_time` time DEFAULT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `attendance_logs`
--

CREATE TABLE `attendance_logs` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `log_date` date NOT NULL,
  `time_in` datetime DEFAULT NULL,
  `time_out` datetime DEFAULT NULL,
  `total_hours` decimal(5,2) DEFAULT NULL,
  `overtime_hours` decimal(5,2) DEFAULT 0.00,
  `status` enum('present','absent','late','half_day','on_leave') DEFAULT 'present',
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `break_start` datetime DEFAULT NULL,
  `break_end` datetime DEFAULT NULL,
  `late_minutes` int(11) DEFAULT 0,
  `ot_hours` decimal(6,4) DEFAULT 0.0000,
  `method` varchar(20) DEFAULT 'qr',
  `flagged_reason` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `attendance_logs`
--

INSERT INTO `attendance_logs` (`id`, `employee_id`, `log_date`, `time_in`, `time_out`, `total_hours`, `overtime_hours`, `status`, `remarks`, `created_at`, `updated_at`, `break_start`, `break_end`, `late_minutes`, `ot_hours`, `method`, `flagged_reason`) VALUES
(1, 1, '2026-03-10', '2026-03-10 08:02:00', '2026-03-10 17:15:00', 8.22, 0.25, 'present', NULL, '2026-03-17 05:46:49', '2026-03-17 05:46:49', NULL, NULL, 0, 0.0000, 'qr', NULL),
(2, 1, '2026-03-11', '2026-03-11 08:10:00', '2026-03-11 17:00:00', 7.83, 0.00, 'present', NULL, '2026-03-17 05:46:49', '2026-03-17 05:46:49', NULL, NULL, 0, 0.0000, 'qr', NULL),
(3, 1, '2026-03-12', '2026-03-12 08:30:00', '2026-03-12 17:00:00', 7.50, 0.00, 'late', NULL, '2026-03-17 05:46:49', '2026-03-17 05:46:49', NULL, NULL, 0, 0.0000, 'qr', NULL),
(4, 1, '2026-03-13', NULL, NULL, 0.00, 0.00, 'absent', NULL, '2026-03-17 05:46:49', '2026-03-17 05:46:49', NULL, NULL, 0, 0.0000, 'qr', NULL),
(5, 1, '2026-03-14', '2026-03-14 08:00:00', '2026-03-14 17:00:00', 8.00, 0.00, 'present', NULL, '2026-03-17 05:46:49', '2026-03-17 05:46:49', NULL, NULL, 0, 0.0000, 'qr', NULL),
(8, 18, '2026-03-20', '2026-03-20 06:19:33', '2026-03-20 06:19:49', 0.00, 0.00, 'present', 'No shift scheduled for today', '2026-03-20 05:19:33', '2026-03-20 05:19:49', '2026-03-20 06:19:38', '2026-03-20 06:19:43', 0, 0.0000, 'manual', 'No shift scheduled for today');

-- --------------------------------------------------------

--
-- Table structure for table `audit_logs`
--

CREATE TABLE `audit_logs` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `action` varchar(80) NOT NULL,
  `module` varchar(80) DEFAULT NULL,
  `record_id` int(11) DEFAULT NULL,
  `old_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`old_data`)),
  `new_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`new_data`)),
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `audit_logs`
--

INSERT INTO `audit_logs` (`id`, `user_id`, `action`, `module`, `record_id`, `old_data`, `new_data`, `ip_address`, `created_at`) VALUES
(1, 2, 'CLAIM_APPROVE', 'claims', 1, NULL, NULL, '::1', '2026-03-20 13:52:35'),
(2, 2, 'CLAIM_REIMBURSE', 'claims', 1, NULL, NULL, '::1', '2026-03-20 13:52:44'),
(3, 2, 'CLAIM_APPROVE', 'claims', 10, NULL, NULL, '::1', '2026-03-20 14:43:34'),
(4, 2, 'CLAIM_REIMBURSE', 'claims', 10, NULL, NULL, '::1', '2026-03-20 14:43:39');

-- --------------------------------------------------------

--
-- Table structure for table `benefits`
--

CREATE TABLE `benefits` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `type` enum('HMO','Life Insurance','Allowance','Other') NOT NULL,
  `description` text DEFAULT NULL,
  `amount` decimal(12,2) DEFAULT 0.00,
  `is_active` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `benefits`
--

INSERT INTO `benefits` (`id`, `name`, `type`, `description`, `amount`, `is_active`) VALUES
(1, 'Maxicare Health Plan', 'HMO', 'Comprehensive health insurance coverage', 500.00, 1),
(2, 'Medicard Plus', 'HMO', 'Premium health coverage with dental', 800.00, 1),
(3, 'Group Life Insurance', 'Life Insurance', 'Basic life insurance coverage', 200.00, 1),
(4, 'Transportation Allowance', 'Allowance', 'Monthly transportation reimbursement', 3000.00, 1),
(5, 'Meal Allowance', 'Allowance', 'Daily meal allowance', 2500.00, 1),
(6, 'Communication Allowance', 'Allowance', 'Phone/internet reimbursement', 1500.00, 1),
(7, 'Maxicare Basic', 'HMO', 'Basic HMO coverage for all employees', 500.00, 1),
(8, 'Maxicare Premium', 'HMO', 'Premium HMO with dental and optical coverage', 1200.00, 1),
(9, 'Sun Life Term', 'Life Insurance', 'Group term life insurance', 300.00, 1),
(10, 'Rice Allowance', 'Allowance', 'Monthly rice allowance', 1500.00, 1),
(11, 'Transportation', 'Allowance', 'Monthly transportation allowance', 2000.00, 1);

-- --------------------------------------------------------

--
-- Table structure for table `career_paths`
--

CREATE TABLE `career_paths` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `current_position` varchar(100) DEFAULT NULL,
  `target_position` varchar(100) DEFAULT NULL,
  `target_date` date DEFAULT NULL,
  `skills_needed` text DEFAULT NULL,
  `development_plan` text DEFAULT NULL,
  `status` enum('active','achieved','cancelled') DEFAULT 'active',
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `claims`
--

CREATE TABLE `claims` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `claim_type` varchar(80) NOT NULL DEFAULT 'reimbursement',
  `title` varchar(255) NOT NULL,
  `amount` decimal(10,2) DEFAULT 0.00,
  `receipt_path` varchar(500) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `status` enum('pending','manager_approved','hr_approved','approved','rejected','paid','draft') DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_notes` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `reimbursed_at` datetime DEFAULT NULL,
  `reimbursed_by` int(11) DEFAULT NULL,
  `reimbursement_method` enum('cash','bank_transfer','payroll') DEFAULT NULL,
  `payroll_period` varchar(20) DEFAULT NULL,
  `claim_type_id` int(11) DEFAULT NULL,
  `claim_date` date DEFAULT NULL,
  `manager_id` int(11) DEFAULT NULL,
  `manager_action` varchar(20) DEFAULT NULL,
  `manager_note` text DEFAULT NULL,
  `manager_acted_at` datetime DEFAULT NULL,
  `hr_id` int(11) DEFAULT NULL,
  `hr_action` varchar(20) DEFAULT NULL,
  `hr_note` text DEFAULT NULL,
  `hr_acted_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `claims`
--

INSERT INTO `claims` (`id`, `employee_id`, `claim_type`, `title`, `amount`, `receipt_path`, `description`, `status`, `reviewed_by`, `reviewed_at`, `review_notes`, `created_at`, `reimbursed_at`, `reimbursed_by`, `reimbursement_method`, `payroll_period`, `claim_type_id`, `claim_date`, `manager_id`, `manager_action`, `manager_note`, `manager_acted_at`, `hr_id`, `hr_action`, `hr_note`, `hr_acted_at`, `updated_at`) VALUES
(1, 18, 'reimbursement', 'Communication - Mar 20, 2026', 1000.00, 'rcpt_1_1773985902.jpg', 'fgafadsasd', 'paid', NULL, NULL, NULL, '2026-03-20 13:51:42', '2026-03-20 06:52:44', 1, 'bank_transfer', NULL, 4, '2026-03-20', 1, 'approved', '', '2026-03-20 06:51:52', 1, 'approved', '', '2026-03-20 06:52:35', NULL),
(2, 18, 'reimbursement', 'Communication - Mar 20, 2026', 1000.00, 'rcpt_2_1773985936.jpg', 'fgafadsasd', 'rejected', NULL, NULL, NULL, '2026-03-20 13:52:16', NULL, NULL, NULL, NULL, 4, '2026-03-20', NULL, NULL, NULL, NULL, NULL, NULL, 'Cancelled by employee', '2026-03-20 14:29:14', NULL),
(3, 18, 'reimbursement', 'Communication - Mar 20, 2026', 1000.00, 'rcpt_3_1773985986.jpg', 'fgafadsasd', 'rejected', NULL, NULL, NULL, '2026-03-20 13:53:06', NULL, NULL, NULL, NULL, 4, '2026-03-20', NULL, NULL, NULL, NULL, NULL, NULL, 'Cancelled by employee', '2026-03-20 14:29:12', NULL),
(4, 18, 'reimbursement', '', 1000.00, 'rcpt_4_1773988147.jpg', 'fgafadsasd', 'rejected', NULL, NULL, NULL, '2026-03-20 14:29:07', NULL, NULL, NULL, NULL, 4, '2026-03-20', NULL, NULL, NULL, NULL, NULL, NULL, 'Cancelled by employee', '2026-03-20 14:29:10', NULL),
(5, 18, 'reimbursement', '', 4000.00, 'rcpt_5_1773988174.jpg', 'fadfad', 'manager_approved', NULL, NULL, NULL, '2026-03-20 14:29:34', NULL, NULL, NULL, NULL, 1, '2026-03-20', 1, 'approved', '', '2026-03-20 07:29:51', NULL, NULL, NULL, NULL, NULL),
(6, 18, 'reimbursement', '', 4000.00, 'rcpt_6_1773988207.jpg', 'fadfad', 'rejected', NULL, NULL, NULL, '2026-03-20 14:30:07', NULL, NULL, NULL, NULL, 1, '2026-03-20', NULL, NULL, NULL, NULL, NULL, NULL, 'Cancelled by employee', '2026-03-20 14:42:36', NULL),
(7, 18, 'reimbursement', '', 4000.00, 'rcpt_7_1773988219.jpg', 'fadfad', 'rejected', NULL, NULL, NULL, '2026-03-20 14:30:19', NULL, NULL, NULL, NULL, 1, '2026-03-20', NULL, NULL, NULL, NULL, NULL, NULL, 'Cancelled by employee', '2026-03-20 14:42:35', NULL),
(8, 18, 'reimbursement', '', 4000.00, 'rcpt_8_1773988333.jpg', 'fadfad', 'rejected', NULL, NULL, NULL, '2026-03-20 14:32:13', NULL, NULL, NULL, NULL, 1, '2026-03-20', NULL, NULL, NULL, NULL, NULL, NULL, 'Cancelled by employee', '2026-03-20 14:42:34', NULL),
(9, 18, 'reimbursement', '', 4000.00, 'rcpt_9_1773988951.jpg', 'fadfad', 'rejected', NULL, NULL, NULL, '2026-03-20 14:42:31', NULL, NULL, NULL, NULL, 1, '2026-03-20', NULL, NULL, NULL, NULL, NULL, NULL, 'Cancelled by employee', '2026-03-20 14:42:33', NULL),
(10, 18, 'reimbursement', '', 1000.00, 'rcpt_10_1773988973.jpg', 'fafafa', 'paid', NULL, NULL, NULL, '2026-03-20 14:42:53', '2026-03-20 07:43:39', 1, 'bank_transfer', NULL, 4, '2026-03-20', 1, 'approved', '', '2026-03-20 07:43:02', 1, 'approved', '', '2026-03-20 07:43:34', NULL),
(11, 18, 'reimbursement', '', 1000.00, 'rcpt_11_1773988988.jpg', 'fafafa', 'pending', NULL, NULL, NULL, '2026-03-20 14:43:08', NULL, NULL, NULL, NULL, 4, '2026-03-20', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(12, 18, 'reimbursement', '', 1000.00, 'rcpt_12_1773989029.jpg', 'fafafa', 'pending', NULL, NULL, NULL, '2026-03-20 14:43:49', NULL, NULL, NULL, NULL, 4, '2026-03-20', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `claim_approvals`
--

CREATE TABLE `claim_approvals` (
  `id` int(11) NOT NULL,
  `claim_id` int(11) NOT NULL,
  `approver_id` int(11) NOT NULL,
  `level` enum('manager','finance','hr','admin') NOT NULL,
  `action` enum('approved','rejected') NOT NULL,
  `note` text DEFAULT NULL,
  `acted_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `claim_approvals`
--

INSERT INTO `claim_approvals` (`id`, `claim_id`, `approver_id`, `level`, `action`, `note`, `acted_at`) VALUES
(1, 1, 1, 'manager', 'approved', '', '2026-03-20 13:51:52'),
(2, 1, 1, 'finance', 'approved', '', '2026-03-20 13:52:35'),
(3, 1, 1, 'admin', 'approved', 'Marked as reimbursed via bank_transfer', '2026-03-20 13:52:44'),
(4, 5, 1, 'manager', 'approved', '', '2026-03-20 14:29:51'),
(5, 10, 1, 'manager', 'approved', '', '2026-03-20 14:43:02'),
(6, 10, 1, 'finance', 'approved', '', '2026-03-20 14:43:34'),
(7, 10, 1, 'admin', 'approved', 'Marked as reimbursed via bank_transfer', '2026-03-20 14:43:39');

-- --------------------------------------------------------

--
-- Table structure for table `claim_attachments`
--

CREATE TABLE `claim_attachments` (
  `id` int(11) NOT NULL,
  `claim_id` int(11) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_name` varchar(255) DEFAULT NULL,
  `uploaded_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `claim_attachments`
--

INSERT INTO `claim_attachments` (`id`, `claim_id`, `file_path`, `file_name`, `uploaded_at`) VALUES
(1, 1, 'rcpt_1_1773985902.jpg', 'TO-BE Leave Management.jpg', '2026-03-20 13:51:42'),
(2, 2, 'rcpt_2_1773985936.jpg', 'TO-BE Leave Management.jpg', '2026-03-20 13:52:16'),
(3, 3, 'rcpt_3_1773985986.jpg', 'TO-BE Leave Management.jpg', '2026-03-20 13:53:06'),
(4, 4, 'rcpt_4_1773988147.jpg', 'TO-BE Leave Management.jpg', '2026-03-20 14:29:07'),
(5, 5, 'rcpt_5_1773988174.jpg', 'Use Case Competency.jpg', '2026-03-20 14:29:34'),
(6, 6, 'rcpt_6_1773988207.jpg', 'Use Case Competency.jpg', '2026-03-20 14:30:07'),
(7, 7, 'rcpt_7_1773988219.jpg', 'Use Case Competency.jpg', '2026-03-20 14:30:19'),
(8, 8, 'rcpt_8_1773988333.jpg', 'Use Case Competency.jpg', '2026-03-20 14:32:13'),
(9, 9, 'rcpt_9_1773988951.jpg', 'Use Case Competency.jpg', '2026-03-20 14:42:31'),
(10, 10, 'rcpt_10_1773988973.jpg', 'AS-IS Competency Management.jpg', '2026-03-20 14:42:53'),
(11, 11, 'rcpt_11_1773988988.jpg', 'AS-IS Competency Management.jpg', '2026-03-20 14:43:08'),
(12, 12, 'rcpt_12_1773989029.jpg', 'AS-IS Competency Management.jpg', '2026-03-20 14:43:49');

-- --------------------------------------------------------

--
-- Table structure for table `claim_types`
--

CREATE TABLE `claim_types` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `code` varchar(20) NOT NULL,
  `max_amount` decimal(12,2) DEFAULT NULL COMMENT 'NULL = no limit',
  `requires_receipt` tinyint(1) DEFAULT 1,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `claim_types`
--

INSERT INTO `claim_types` (`id`, `name`, `code`, `max_amount`, `requires_receipt`, `is_active`, `created_at`) VALUES
(1, 'Transportation', 'TRANS', 5000.00, 1, 1, '2026-03-19 04:11:10'),
(2, 'Meal Allowance', 'MEAL', 3000.00, 1, 1, '2026-03-19 04:11:10'),
(3, 'Medical/Health', 'MED', 10000.00, 1, 1, '2026-03-19 04:11:10'),
(4, 'Communication', 'COMM', 2000.00, 1, 1, '2026-03-19 04:11:10'),
(5, 'Training/Education', 'TRAIN', 20000.00, 1, 1, '2026-03-19 04:11:10'),
(6, 'Entertainment', 'ENT', 10000.00, 1, 1, '2026-03-19 04:11:10'),
(7, 'Miscellaneous', 'MISC', 5000.00, 0, 1, '2026-03-19 04:11:10'),
(15, 'Office Supplies', 'SUPP', 5000.00, 1, 1, '2026-03-19 17:22:39'),
(16, 'Other', 'OTHER', NULL, 1, 1, '2026-03-19 17:22:39');

-- --------------------------------------------------------

--
-- Table structure for table `compensation_plans`
--

CREATE TABLE `compensation_plans` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `plan_type` enum('Salary Adjustment','Bonus','Incentive','Promotion') NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `effective_date` date NOT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('Pending','Approved','Rejected','Applied') DEFAULT 'Pending',
  `approved_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `compensation_plans`
--

INSERT INTO `compensation_plans` (`id`, `employee_id`, `plan_type`, `amount`, `effective_date`, `reason`, `status`, `approved_by`, `created_at`) VALUES
(5, 1, 'Salary Adjustment', 5000.00, '2026-04-18', 'Performance-based increase', 'Approved', 1, '2026-03-19 09:45:12');

-- --------------------------------------------------------

--
-- Table structure for table `competencies`
--

CREATE TABLE `competencies` (
  `id` int(11) NOT NULL,
  `category_id` int(11) DEFAULT NULL,
  `name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `competencies`
--

INSERT INTO `competencies` (`id`, `category_id`, `name`, `description`, `created_at`) VALUES
(1, 1, 'Culinary Arts', 'Cooking techniques and food preparation', '2026-03-15 06:35:32'),
(2, 1, 'Food Safety & Hygiene', 'HACCP and food safety standards', '2026-03-15 06:35:32'),
(3, 2, 'Team Management', 'Leading and managing teams effectively', '2026-03-15 06:35:32'),
(4, 3, 'Guest Communication', 'Effective communication with guests', '2026-03-15 06:35:32'),
(5, 4, 'Service Excellence', 'Delivering exceptional guest experiences', '2026-03-15 06:35:32'),
(6, 1, 'Inventory Management', 'Stock control and procurement', '2026-03-15 06:35:32'),
(1, 1, 'Culinary Arts', 'Cooking techniques and food preparation', '2026-03-15 06:35:32'),
(2, 1, 'Food Safety & Hygiene', 'HACCP and food safety standards', '2026-03-15 06:35:32'),
(3, 2, 'Team Management', 'Leading and managing teams effectively', '2026-03-15 06:35:32'),
(4, 3, 'Guest Communication', 'Effective communication with guests', '2026-03-15 06:35:32'),
(5, 4, 'Service Excellence', 'Delivering exceptional guest experiences', '2026-03-15 06:35:32'),
(6, 1, 'Inventory Management', 'Stock control and procurement', '2026-03-15 06:35:32'),
(1, 1, 'Culinary Arts', 'Cooking techniques and food preparation', '2026-03-15 06:35:32'),
(2, 1, 'Food Safety & Hygiene', 'HACCP and food safety standards', '2026-03-15 06:35:32'),
(3, 2, 'Team Management', 'Leading and managing teams effectively', '2026-03-15 06:35:32'),
(4, 3, 'Guest Communication', 'Effective communication with guests', '2026-03-15 06:35:32'),
(5, 4, 'Service Excellence', 'Delivering exceptional guest experiences', '2026-03-15 06:35:32'),
(6, 1, 'Inventory Management', 'Stock control and procurement', '2026-03-15 06:35:32');

-- --------------------------------------------------------

--
-- Table structure for table `competency_assessments`
--

CREATE TABLE `competency_assessments` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `assessor_id` int(11) NOT NULL COMMENT 'HR or Supervisor conducting the assessment',
  `assessment_date` date NOT NULL,
  `assessment_type` enum('initial','periodic','post_training','self_assessment') DEFAULT 'periodic',
  `status` enum('draft','completed','approved') DEFAULT 'draft',
  `overall_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Formal competency assessment sessions per employee';

-- --------------------------------------------------------

--
-- Table structure for table `competency_assessment_details`
--

CREATE TABLE `competency_assessment_details` (
  `id` int(11) NOT NULL,
  `assessment_id` int(11) NOT NULL,
  `competency_id` int(11) NOT NULL,
  `score` decimal(5,2) DEFAULT 0.00 COMMENT 'Numeric score 0-100',
  `level_awarded` enum('not_assessed','beginner','intermediate','advanced') DEFAULT 'not_assessed',
  `evidence_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Per-competency results within an assessment session';

-- --------------------------------------------------------

--
-- Table structure for table `competency_categories`
--

CREATE TABLE `competency_categories` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `competency_categories`
--

INSERT INTO `competency_categories` (`id`, `name`, `description`) VALUES
(1, 'Technical Skills', 'Job-specific technical competencies'),
(2, 'Leadership', 'Management and leadership competencies'),
(3, 'Communication', 'Interpersonal and communication skills'),
(4, 'Customer Service', 'Guest relations and service quality'),
(1, 'Technical Skills', 'Job-specific technical competencies'),
(2, 'Leadership', 'Management and leadership competencies'),
(3, 'Communication', 'Interpersonal and communication skills'),
(4, 'Customer Service', 'Guest relations and service quality'),
(1, 'Technical Skills', 'Job-specific technical competencies'),
(2, 'Leadership', 'Management and leadership competencies'),
(3, 'Communication', 'Interpersonal and communication skills'),
(4, 'Customer Service', 'Guest relations and service quality');

-- --------------------------------------------------------

--
-- Table structure for table `competency_framework_versions`
--

CREATE TABLE `competency_framework_versions` (
  `id` int(11) NOT NULL,
  `job_position_id` int(11) NOT NULL,
  `version_no` varchar(10) NOT NULL DEFAULT '1.0',
  `effective_date` date NOT NULL,
  `description` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `is_current` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Version control for competency frameworks per job position';

--
-- Dumping data for table `competency_framework_versions`
--

INSERT INTO `competency_framework_versions` (`id`, `job_position_id`, `version_no`, `effective_date`, `description`, `created_by`, `is_current`, `created_at`) VALUES
(1, 1, '1.0', '2026-01-01', 'Initial framework - Executive Chef', NULL, 1, '2026-03-17 04:59:16'),
(2, 2, '1.0', '2026-01-01', 'Initial framework - Sous Chef', NULL, 1, '2026-03-17 04:59:16'),
(3, 3, '1.0', '2026-01-01', 'Initial framework - Front Desk Officer', NULL, 1, '2026-03-17 04:59:16'),
(4, 5, '1.0', '2026-01-01', 'Initial framework - F&B Supervisor', NULL, 1, '2026-03-17 04:59:16'),
(1, 1, '1.0', '2026-01-01', 'Initial framework - Executive Chef', NULL, 1, '2026-03-17 04:59:16'),
(2, 2, '1.0', '2026-01-01', 'Initial framework - Sous Chef', NULL, 1, '2026-03-17 04:59:16'),
(3, 3, '1.0', '2026-01-01', 'Initial framework - Front Desk Officer', NULL, 1, '2026-03-17 04:59:16'),
(4, 5, '1.0', '2026-01-01', 'Initial framework - F&B Supervisor', NULL, 1, '2026-03-17 04:59:16'),
(1, 1, '1.0', '2026-01-01', 'Initial framework - Executive Chef', NULL, 1, '2026-03-17 04:59:16'),
(2, 2, '1.0', '2026-01-01', 'Initial framework - Sous Chef', NULL, 1, '2026-03-17 04:59:16'),
(3, 3, '1.0', '2026-01-01', 'Initial framework - Front Desk Officer', NULL, 1, '2026-03-17 04:59:16'),
(4, 5, '1.0', '2026-01-01', 'Initial framework - F&B Supervisor', NULL, 1, '2026-03-17 04:59:16');

-- --------------------------------------------------------

--
-- Table structure for table `competency_gap_analysis`
--

CREATE TABLE `competency_gap_analysis` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `competency_id` int(11) NOT NULL,
  `required_level` enum('beginner','intermediate','advanced') NOT NULL,
  `current_level` enum('beginner','intermediate','advanced','not_assessed') DEFAULT 'not_assessed',
  `gap_level` int(11) DEFAULT 0,
  `status` enum('open','in_training','closed','re_assessed') DEFAULT 'open',
  `priority` enum('low','medium','high','critical') DEFAULT 'medium',
  `gap_notes` text DEFAULT NULL,
  `auto_assigned` tinyint(1) DEFAULT 0 COMMENT '1 = training was auto-assigned from this gap',
  `gap_status` enum('Open','In Progress','Closed') NOT NULL DEFAULT 'Open',
  `resolved_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `analysis_date` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `competency_level_history`
--

CREATE TABLE `competency_level_history` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `competency_id` int(11) NOT NULL,
  `previous_level` enum('not_assessed','beginner','intermediate','advanced') DEFAULT 'not_assessed',
  `new_level` enum('not_assessed','beginner','intermediate','advanced') NOT NULL,
  `change_reason` enum('initial_assessment','post_training','re_assessment','manual_update','self_assessment') DEFAULT 're_assessment',
  `training_id` int(11) DEFAULT NULL COMMENT 'Training that triggered this level change',
  `program_id` int(11) DEFAULT NULL,
  `assessment_id` int(11) DEFAULT NULL,
  `changed_by` int(11) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `changed_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Audit log of all competency level changes per employee (Step 7 & 8)';

-- --------------------------------------------------------

--
-- Table structure for table `competency_training_map`
--

CREATE TABLE `competency_training_map` (
  `id` int(11) NOT NULL,
  `competency_id` int(11) NOT NULL,
  `training_id` int(11) DEFAULT NULL COMMENT 'Links to training_programs',
  `program_id` int(11) DEFAULT NULL COMMENT 'Links to learning_programs',
  `target_level` enum('beginner','intermediate','advanced') DEFAULT 'intermediate' COMMENT 'Level the training aims to bring employee to',
  `is_primary` tinyint(1) DEFAULT 0 COMMENT '1 = primary/recommended training for this competency gap',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Maps competencies to training/learning programs (Step 4)';

--
-- Dumping data for table `competency_training_map`
--

INSERT INTO `competency_training_map` (`id`, `competency_id`, `training_id`, `program_id`, `target_level`, `is_primary`, `created_at`) VALUES
(1, 2, 1, NULL, 'advanced', 1, '2026-03-17 04:59:16'),
(2, 3, 2, NULL, 'intermediate', 1, '2026-03-17 04:59:16'),
(3, 4, 3, NULL, 'advanced', 1, '2026-03-17 04:59:16'),
(4, 5, 3, NULL, 'advanced', 0, '2026-03-17 04:59:16'),
(1, 2, 1, NULL, 'advanced', 1, '2026-03-17 04:59:16'),
(2, 3, 2, NULL, 'intermediate', 1, '2026-03-17 04:59:16'),
(3, 4, 3, NULL, 'advanced', 1, '2026-03-17 04:59:16'),
(4, 5, 3, NULL, 'advanced', 0, '2026-03-17 04:59:16'),
(1, 2, 1, NULL, 'advanced', 1, '2026-03-17 04:59:16'),
(2, 3, 2, NULL, 'intermediate', 1, '2026-03-17 04:59:16'),
(3, 4, 3, NULL, 'advanced', 1, '2026-03-17 04:59:16'),
(4, 5, 3, NULL, 'advanced', 0, '2026-03-17 04:59:16');

-- --------------------------------------------------------

--
-- Table structure for table `competency_training_recommendations`
--

CREATE TABLE `competency_training_recommendations` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `competency_id` int(11) NOT NULL,
  `gap_id` int(11) DEFAULT NULL,
  `recommended_training_id` int(11) DEFAULT NULL,
  `recommended_program_id` int(11) DEFAULT NULL,
  `recommendation_notes` text DEFAULT NULL,
  `status` enum('pending','in_progress','completed') DEFAULT 'pending',
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `departments`
--

CREATE TABLE `departments` (
  `id` int(11) NOT NULL,
  `dept_name` varchar(100) NOT NULL,
  `name` varchar(100) GENERATED ALWAYS AS (`dept_name`) STORED COMMENT 'HR2 compatibility alias for dept_name',
  `dept_code` varchar(20) DEFAULT '' COMMENT 'HR1 department code',
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `departments`
--

INSERT INTO `departments` (`id`, `dept_name`, `dept_code`, `description`, `created_at`) VALUES
(1, 'Kitchen', 'KIT', 'Food preparation and culinary operations', '2026-03-17 05:17:35'),
(2, 'Front Desk', 'FRD', 'Guest reception and check-in/check-out', '2026-03-17 05:17:35'),
(3, 'Housekeeping', 'HSK', 'Room cleaning and maintenance', '2026-03-17 05:17:35'),
(4, 'Food & Beverage', 'FNB', 'Restaurant and bar service', '2026-03-17 05:17:35'),
(5, 'Human Resources', 'HR', 'Employee management and recruitment', '2026-03-17 05:17:35'),
(6, 'Administration', 'ADM', 'General administrative functions', '2026-03-17 05:17:35'),
(7, 'Security', 'SEC', 'Hotel security and safety', '2026-03-17 05:17:35'),
(8, 'Maintenance', 'MNT', 'Facilities and equipment maintenance', '2026-03-17 05:17:35'),
(9, 'Logistics', 'LG', NULL, '2026-03-19 17:14:39'),
(10, 'Finance', 'FN', NULL, '2026-03-19 17:16:27');

-- --------------------------------------------------------

--
-- Table structure for table `employees`
--

CREATE TABLE `employees` (
  `id` int(11) NOT NULL,
  `employee_no` varchar(20) NOT NULL,
  `applicant_id` int(11) DEFAULT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `email` varchar(150) DEFAULT NULL,
  `password` varchar(255) DEFAULT NULL COMMENT 'HR2 login password (bcrypt)',
  `phone` varchar(20) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `position` varchar(100) DEFAULT NULL,
  `job_position_id` int(11) DEFAULT NULL COMMENT 'HR2 job_positions.id reference',
  `department_id` int(11) DEFAULT NULL,
  `supervisor_id` int(11) DEFAULT NULL COMMENT 'HR2 self-reference supervisor',
  `employment_type` enum('regular','probationary','contractual','part_time') DEFAULT 'probationary',
  `role` enum('hr_manager','supervisor','employee') DEFAULT 'employee' COMMENT 'HR2 access role',
  `date_hired` date DEFAULT NULL,
  `salary` decimal(10,2) DEFAULT NULL,
  `status` enum('active','inactive','resigned','terminated','on_leave') DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `avatar_color` varchar(20) DEFAULT '#6366f1',
  `dept_id` int(11) GENERATED ALWAYS AS (`department_id`) STORED COMMENT 'HR3 compatibility alias for department_id',
  `employee_status` enum('onboarding','active','inactive','resigned','terminated') DEFAULT 'onboarding'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `employees`
--

INSERT INTO `employees` (`id`, `employee_no`, `applicant_id`, `first_name`, `last_name`, `email`, `password`, `phone`, `address`, `position`, `job_position_id`, `department_id`, `supervisor_id`, `employment_type`, `role`, `date_hired`, `salary`, `status`, `created_at`, `avatar_color`, `employee_status`) VALUES
(1, 'EMP-2024-001', 2, 'Juan', 'Dela Cruz', 'juan.dc@email.com', NULL, '09181234567', NULL, 'Waiter', NULL, 4, NULL, 'probationary', 'employee', '2024-02-01', 18000.00, 'active', '2026-03-17 05:17:35', '#6366f1', 'onboarding'),
(14, 'EMP-2026-006', 7, 'natad', '', 'natad@gmail.com', NULL, '09657896541', NULL, 'Software Engineer', NULL, NULL, NULL, 'probationary', 'employee', '2026-03-17', NULL, 'active', '2026-03-17 15:53:05', '#6366f1', 'active'),
(18, 'EMP-2026-009', 8, 'Nico', 'Gabule', 'nicogabule4@gmail.com', NULL, '0932657856', NULL, 'Receptionist', NULL, NULL, NULL, 'probationary', 'employee', '2026-03-19', NULL, 'active', '2026-03-19 18:17:28', '#6366f1', 'active');

-- --------------------------------------------------------

--
-- Table structure for table `employee_accounts`
--

CREATE TABLE `employee_accounts` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `username` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `temp_password` varchar(100) DEFAULT NULL,
  `must_change_password` tinyint(1) DEFAULT 1,
  `role` enum('employee') DEFAULT 'employee',
  `is_active` tinyint(1) DEFAULT 1,
  `last_login` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `qr_token` varchar(64) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `employee_accounts`
--

INSERT INTO `employee_accounts` (`id`, `employee_id`, `username`, `password`, `temp_password`, `must_change_password`, `role`, `is_active`, `last_login`, `created_at`, `updated_at`, `qr_token`) VALUES
(3, 14, 'natad.', '$2y$10$ZKe36mkYzSzb841SBaiKZufeQLg48/g59fS2NwM92v4/hgTS71N6u', 'Welcome@2026', 0, 'employee', 1, '2026-03-20 02:13:22', '2026-03-17 15:53:05', '2026-03-19 18:13:22', '4295a440a2a63cd87ab29f58cdb05cbe'),
(6, 18, 'nico.gabule', '$2y$10$dfTzyvDGppCkaIjh1a7n3OTuAQjS15MueiIzETGEl.ekiqI0JKuYC', 'Welcome@2026', 0, 'employee', 1, '2026-03-20 20:41:01', '2026-03-19 18:17:28', '2026-03-20 12:41:01', 'fa4601170f52075fbea36854c64b5313');

-- --------------------------------------------------------

--
-- Table structure for table `employee_benefits`
--

CREATE TABLE `employee_benefits` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `benefit_id` int(11) NOT NULL,
  `enrolled_date` date NOT NULL,
  `expiry_date` date DEFAULT NULL,
  `status` enum('Active','Inactive','Expired') DEFAULT 'Active',
  `coverage_amount` decimal(12,2) DEFAULT 0.00
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `employee_competencies`
--

CREATE TABLE `employee_competencies` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `competency_id` int(11) NOT NULL,
  `current_level` enum('beginner','intermediate','advanced','not_assessed') DEFAULT 'not_assessed',
  `assessed_by` int(11) DEFAULT NULL,
  `assessment_date` date DEFAULT NULL,
  `assessed_at` timestamp NULL DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `rating` decimal(3,1) DEFAULT 0.0,
  `comments` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `employee_competencies`
--

INSERT INTO `employee_competencies` (`id`, `employee_id`, `competency_id`, `current_level`, `assessed_by`, `assessment_date`, `assessed_at`, `notes`, `created_at`, `updated_at`, `rating`, `comments`) VALUES
(1, 2, 1, 'intermediate', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(2, 2, 2, 'beginner', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(3, 3, 4, 'advanced', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(4, 3, 5, 'intermediate', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(5, 4, 3, 'intermediate', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(6, 4, 5, 'advanced', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(0, 14, 4, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 5, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 3, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 1, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 2, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 6, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(1, 2, 1, 'intermediate', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(2, 2, 2, 'beginner', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(3, 3, 4, 'advanced', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(4, 3, 5, 'intermediate', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(5, 4, 3, 'intermediate', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(6, 4, 5, 'advanced', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(0, 14, 4, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 5, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 3, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 1, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 2, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 6, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(1, 2, 1, 'intermediate', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(2, 2, 2, 'beginner', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(3, 3, 4, 'advanced', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(4, 3, 5, 'intermediate', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(5, 4, 3, 'intermediate', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(6, 4, 5, 'advanced', 1, '2026-01-15', '2026-01-14 16:00:00', NULL, '2026-03-15 06:35:32', '2026-03-17 04:37:55', 0.0, NULL),
(0, 14, 4, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 5, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 3, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 1, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 2, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL),
(0, 14, 6, 'beginner', 13, '2026-03-18', NULL, NULL, '2026-03-17 16:21:47', '2026-03-17 16:21:47', 0.0, NULL);

--
-- Triggers `employee_competencies`
--
DELIMITER $$
CREATE TRIGGER `trg_after_competency_update` AFTER UPDATE ON `employee_competencies` FOR EACH ROW BEGIN
  DECLARE v_req_level VARCHAR(20);
  DECLARE v_req_num INT;
  DECLARE v_cur_num INT;

  -- Get required level for this employee's position
  SELECT pc.required_level INTO v_req_level
  FROM position_competencies pc
  JOIN employees e ON e.job_position_id = pc.job_position_id
  WHERE e.id = NEW.employee_id AND pc.competency_id = NEW.competency_id
  LIMIT 1;

  IF v_req_level IS NOT NULL THEN
    SET v_req_num = CASE v_req_level WHEN 'beginner' THEN 1 WHEN 'intermediate' THEN 2 WHEN 'advanced' THEN 3 ELSE 0 END;
    SET v_cur_num = CASE NEW.current_level WHEN 'beginner' THEN 1 WHEN 'intermediate' THEN 2 WHEN 'advanced' THEN 3 ELSE 0 END;

    -- If gap closed, update gap analysis
    IF v_cur_num >= v_req_num THEN
      UPDATE competency_gap_analysis
        SET status = 'closed', resolved_at = NOW(), updated_at = CURRENT_TIMESTAMP
      WHERE employee_id = NEW.employee_id
        AND competency_id = NEW.competency_id
        AND status NOT IN ('closed');
    END IF;
  END IF;
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `trg_log_competency_level_change` AFTER UPDATE ON `employee_competencies` FOR EACH ROW BEGIN
  IF OLD.current_level != NEW.current_level THEN
    INSERT INTO competency_level_history
      (employee_id, competency_id, previous_level, new_level, change_reason, changed_by, changed_at)
    VALUES
      (NEW.employee_id, NEW.competency_id, OLD.current_level, NEW.current_level,
       'manual_update', NEW.assessed_by, NOW());
  END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `employee_documents`
--

CREATE TABLE `employee_documents` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `doc_type` varchar(100) NOT NULL,
  `doc_filename` varchar(255) NOT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `is_verified` tinyint(1) DEFAULT 0,
  `verified_by` int(11) DEFAULT NULL,
  `onboarding_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `employee_feedback`
--

CREATE TABLE `employee_feedback` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `feedback_type` enum('training_feedback','program_feedback','general_feedback','manager_feedback') DEFAULT 'training_feedback',
  `training_id` int(11) DEFAULT NULL,
  `program_id` int(11) DEFAULT NULL,
  `training_record_id` int(11) DEFAULT NULL,
  `rating` int(11) DEFAULT NULL COMMENT '1-5 stars',
  `content_rating` int(11) DEFAULT NULL,
  `trainer_rating` int(11) DEFAULT NULL,
  `relevance_rating` int(11) DEFAULT NULL COMMENT '1-5: Was training relevant to my job?',
  `application_rating` int(11) DEFAULT NULL COMMENT '1-5: Can I apply what I learned?',
  `feedback_text` text DEFAULT NULL,
  `improvement_suggestions` text DEFAULT NULL,
  `is_anonymous` tinyint(1) DEFAULT 0,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Employee-submitted training feedback via ESS (Step 3)';

-- --------------------------------------------------------

--
-- Table structure for table `employee_learning`
--

CREATE TABLE `employee_learning` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `program_id` int(11) DEFAULT NULL,
  `material_id` int(11) DEFAULT NULL,
  `status` enum('not_started','in_progress','completed','failed') DEFAULT 'not_started',
  `progress_percent` int(11) DEFAULT 0,
  `score` int(11) DEFAULT 0,
  `learning_hours` decimal(5,2) DEFAULT 0.00,
  `started_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `assigned_by` int(11) DEFAULT NULL,
  `gap_id` int(11) DEFAULT NULL COMMENT 'Linked competency_gap_analysis.id if auto-assigned',
  `assignment_type` enum('manual','auto_gap','self_enrolled','mandatory') DEFAULT 'manual',
  `due_date` date DEFAULT NULL,
  `certificate_no` varchar(100) DEFAULT NULL,
  `certificate_issued_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `employee_learning`
--

INSERT INTO `employee_learning` (`id`, `employee_id`, `program_id`, `material_id`, `status`, `progress_percent`, `score`, `learning_hours`, `started_at`, `completed_at`, `updated_at`, `assigned_by`, `gap_id`, `assignment_type`, `due_date`, `certificate_no`, `certificate_issued_at`) VALUES
(1, 4, 1, NULL, 'not_started', 0, 0, 0.00, NULL, NULL, '2026-03-17 05:00:24', 1, NULL, 'manual', NULL, NULL, NULL),
(0, 12, 1, NULL, 'not_started', 0, 0, 0.00, NULL, NULL, '2026-03-17 07:07:39', 10, NULL, 'manual', NULL, NULL, NULL),
(1, 4, 1, NULL, 'not_started', 0, 0, 0.00, NULL, NULL, '2026-03-17 05:00:24', 1, NULL, 'manual', NULL, NULL, NULL),
(0, 12, 1, NULL, 'not_started', 0, 0, 0.00, NULL, NULL, '2026-03-17 07:07:39', 10, NULL, 'manual', NULL, NULL, NULL),
(1, 4, 1, NULL, 'not_started', 0, 0, 0.00, NULL, NULL, '2026-03-17 05:00:24', 1, NULL, 'manual', NULL, NULL, NULL),
(0, 12, 1, NULL, 'not_started', 0, 0, 0.00, NULL, NULL, '2026-03-17 07:07:39', 10, NULL, 'manual', NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `employee_profiles`
--

CREATE TABLE `employee_profiles` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `total_competencies_required` int(11) DEFAULT 0,
  `total_competencies_met` int(11) DEFAULT 0,
  `total_competencies_exceeded` int(11) DEFAULT 0,
  `total_gaps` int(11) DEFAULT 0,
  `competency_score` decimal(5,2) DEFAULT 0.00 COMMENT 'Avg competency score 0-100',
  `total_trainings_completed` int(11) DEFAULT 0,
  `total_trainings_failed` int(11) DEFAULT 0,
  `total_certifications` int(11) DEFAULT 0,
  `avg_training_score` decimal(5,2) DEFAULT 0.00,
  `training_pass_rate` decimal(5,2) DEFAULT 0.00,
  `total_training_hours` decimal(8,2) DEFAULT 0.00,
  `last_training_date` date DEFAULT NULL,
  `last_assessment_date` date DEFAULT NULL,
  `open_gaps` int(11) DEFAULT 0,
  `in_training_gaps` int(11) DEFAULT 0,
  `succession_status` enum('not_evaluated','needs_development','potential','ready_for_promotion') DEFAULT 'not_evaluated',
  `succession_target_position_id` int(11) DEFAULT NULL,
  `profile_last_updated` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Consolidated employee profile snapshot for HR decisions (Step 4)';

-- --------------------------------------------------------

--
-- Table structure for table `employee_qualifications`
--

CREATE TABLE `employee_qualifications` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `qualification_type` enum('certification','license','diploma','award','course_completion','internal_badge') DEFAULT 'certification',
  `title` varchar(200) NOT NULL,
  `issuing_body` varchar(200) DEFAULT NULL,
  `training_record_id` int(11) DEFAULT NULL COMMENT 'Source training record if applicable',
  `training_id` int(11) DEFAULT NULL,
  `program_id` int(11) DEFAULT NULL,
  `competency_id` int(11) DEFAULT NULL COMMENT 'Competency this qualifies',
  `certificate_no` varchar(100) DEFAULT NULL,
  `issued_date` date DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `file_path` varchar(255) DEFAULT NULL COMMENT 'Uploaded certificate file',
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Employee certifications and qualifications earned (Step 2/4)';

-- --------------------------------------------------------

--
-- Table structure for table `employee_schedules`
--

CREATE TABLE `employee_schedules` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `shift_id` int(11) NOT NULL,
  `week_start` date NOT NULL,
  `week_end` date NOT NULL,
  `days_assigned` set('Mon','Tue','Wed','Thu','Fri','Sat','Sun') DEFAULT 'Mon,Tue,Wed,Thu,Fri',
  `notes` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `is_published` tinyint(1) DEFAULT 0,
  `published_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ess_enrollments`
--

CREATE TABLE `ess_enrollments` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `enrollment_type` enum('training','learning_program') DEFAULT 'training',
  `training_id` int(11) DEFAULT NULL,
  `program_id` int(11) DEFAULT NULL,
  `reason` text DEFAULT NULL COMMENT 'Why employee wants this training',
  `status` enum('pending_approval','approved','rejected','enrolled','completed','cancelled') DEFAULT 'pending_approval',
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `ess_request_id` int(11) DEFAULT NULL COMMENT 'Linked ess_requests.id',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Employee self-enrollment requests for optional trainings (Step 3 ESS)';

-- --------------------------------------------------------

--
-- Table structure for table `ess_requests`
--

CREATE TABLE `ess_requests` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `request_type` enum('training_request','learning_enrollment','profile_update','competency_review') NOT NULL,
  `request_subtype` varchar(50) DEFAULT NULL COMMENT 'e.g. optional_enrollment, career_feedback, self_nomination',
  `priority` enum('low','normal','high') DEFAULT 'normal',
  `reference_id` int(11) DEFAULT NULL,
  `title` varchar(200) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `review_notes` text DEFAULT NULL,
  `attachments` text DEFAULT NULL COMMENT 'JSON array of file paths',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `evaluation_criteria`
--

CREATE TABLE `evaluation_criteria` (
  `criteria_id` int(11) NOT NULL,
  `criteria_name` varchar(100) NOT NULL,
  `criteria_description` text DEFAULT NULL,
  `max_score` decimal(4,2) DEFAULT 10.00,
  `weight` decimal(4,2) DEFAULT 1.00,
  `is_active` tinyint(1) DEFAULT 1,
  `sort_order` int(11) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `evaluation_criteria`
--

INSERT INTO `evaluation_criteria` (`criteria_id`, `criteria_name`, `criteria_description`, `max_score`, `weight`, `is_active`, `sort_order`) VALUES
(1, 'Job Performance', 'Quality and quantity of work output', 10.00, 1.50, 1, 1),
(2, 'Attendance & Punctuality', 'Consistency in reporting to work on time', 10.00, 1.20, 1, 2),
(3, 'Communication Skills', 'Written and verbal communication effectiveness', 10.00, 1.00, 1, 3),
(4, 'Teamwork & Collaboration', 'Ability to work cooperatively with others', 10.00, 1.00, 1, 4),
(5, 'Productivity', 'Efficient completion of assigned tasks', 10.00, 1.20, 1, 5),
(6, 'Adaptability', 'Ability to adjust to changes and new situations', 10.00, 0.80, 1, 6);

-- --------------------------------------------------------

--
-- Table structure for table `hr1_training_assignments`
--

CREATE TABLE `hr1_training_assignments` (
  `id` int(11) NOT NULL,
  `training_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `assigned_date` date NOT NULL,
  `completion_date` date DEFAULT NULL,
  `progress_percent` int(11) DEFAULT 0,
  `certificate_issued` tinyint(1) DEFAULT 0,
  `certificate_filename` varchar(255) DEFAULT NULL,
  `status` enum('assigned','in_progress','completed','failed') DEFAULT 'assigned'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `hr2_admins`
--

CREATE TABLE `hr2_admins` (
  `id` int(11) NOT NULL,
  `username` varchar(100) NOT NULL,
  `email` varchar(150) NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` varchar(50) NOT NULL DEFAULT 'admin',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_login` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `hr2_admins`
--

INSERT INTO `hr2_admins` (`id`, `username`, `email`, `full_name`, `password`, `role`, `is_active`, `last_login`, `created_at`) VALUES
(1, 'hr2admin', 'admin@hr2.com', 'HR2 Administrator', '$2b$12$8TduyF0Y7TB.Eb7eec0q4uhiofa4G3gpmK0guadSrog4zv9.7LTwC', 'admin', 1, '2026-03-20 01:56:00', '2026-03-20 01:54:03'),
(2, 'hr2admin2', 'hr2admin2@hr2.com', 'HR2 Administrator 2', '$2b$12$Qk.B/KbzlV3K0RN.PZzcn.gDcbykDPCZOyZPzfWcLm97v7lKSb.AK', 'admin', 1, '2026-03-20 22:56:47', '2026-03-20 21:38:27');

-- --------------------------------------------------------

--
-- Table structure for table `hr_request_types`
--

CREATE TABLE `hr_request_types` (
  `id` int(11) NOT NULL,
  `type_name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `sla_days` int(11) DEFAULT 3
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `hr_request_types`
--

INSERT INTO `hr_request_types` (`id`, `type_name`, `description`, `sla_days`) VALUES
(1, 'Certificate of Employment', 'Request for COE for various purposes', 3),
(2, 'ID Replacement', 'Lost or damaged company ID replacement', 5),
(3, 'Payslip Request', 'Request for past payslip copies', 2),
(4, 'Leave Correction', 'Correction of leave records', 3),
(5, 'Document Authentication', 'Authentication of HR documents', 5),
(6, 'General Inquiry', 'General HR-related inquiry', 1);

-- --------------------------------------------------------

--
-- Table structure for table `hr_tickets`
--

CREATE TABLE `hr_tickets` (
  `id` int(11) NOT NULL,
  `ticket_no` varchar(30) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `request_type_id` int(11) NOT NULL,
  `subject` varchar(200) NOT NULL,
  `details` text DEFAULT NULL,
  `attachment_filename` varchar(255) DEFAULT NULL,
  `status` enum('open','in_progress','resolved','closed') DEFAULT 'open',
  `priority` enum('low','normal','high','urgent') DEFAULT 'normal',
  `assigned_to` int(11) DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `resolution_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `hr_tickets`
--

INSERT INTO `hr_tickets` (`id`, `ticket_no`, `employee_id`, `request_type_id`, `subject`, `details`, `attachment_filename`, `status`, `priority`, `assigned_to`, `resolved_at`, `resolution_notes`, `created_at`, `updated_at`) VALUES
(1, 'TKT-2026-001', 18, 1, 'arara', 'fsad', NULL, 'open', 'normal', NULL, NULL, NULL, '2026-03-20 12:42:59', '2026-03-20 12:42:59');

-- --------------------------------------------------------

--
-- Table structure for table `interview_evaluations`
--

CREATE TABLE `interview_evaluations` (
  `evaluation_id` int(11) NOT NULL,
  `candidate_id` int(11) NOT NULL,
  `interview_id` int(11) DEFAULT NULL,
  `communication` tinyint(4) DEFAULT 0 COMMENT '1-10',
  `technical_knowledge` tinyint(4) DEFAULT 0 COMMENT '1-10',
  `problem_solving` tinyint(4) DEFAULT 0 COMMENT '1-10',
  `cultural_fit` tinyint(4) DEFAULT 0 COMMENT '1-10',
  `overall_rating` decimal(4,2) DEFAULT 0.00,
  `feedback` text DEFAULT NULL,
  `evaluated_by` varchar(150) DEFAULT NULL,
  `evaluated_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `interview_evaluations`
--

INSERT INTO `interview_evaluations` (`evaluation_id`, `candidate_id`, `interview_id`, `communication`, `technical_knowledge`, `problem_solving`, `cultural_fit`, `overall_rating`, `feedback`, `evaluated_by`, `evaluated_at`) VALUES
(1, 1, NULL, 10, 10, 10, 10, 10.00, '', 'szaxczxc', '2026-03-17 23:51:33'),
(2, 2, NULL, 8, 9, 8, 10, 8.75, 'hsfg', 'manager', '2026-03-20 02:17:08');

-- --------------------------------------------------------

--
-- Table structure for table `interview_schedule`
--

CREATE TABLE `interview_schedule` (
  `interview_id` int(11) NOT NULL,
  `candidate_id` int(11) NOT NULL,
  `interview_date` date NOT NULL,
  `interview_time` time NOT NULL,
  `interviewer` varchar(150) DEFAULT NULL,
  `interview_type` enum('online','onsite') DEFAULT 'onsite',
  `meeting_link` varchar(255) DEFAULT NULL,
  `location` varchar(255) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('scheduled','completed','cancelled','rescheduled') DEFAULT 'scheduled',
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `jobs`
--

CREATE TABLE `jobs` (
  `id` int(11) NOT NULL,
  `job_no` varchar(20) NOT NULL,
  `title` varchar(150) NOT NULL,
  `company_name` varchar(150) NOT NULL,
  `location` varchar(150) NOT NULL,
  `category` varchar(100) DEFAULT NULL,
  `employment_type` enum('full_time','part_time','contractual','internship') DEFAULT 'full_time',
  `salary_range` varchar(100) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `responsibilities` text DEFAULT NULL,
  `qualifications` text DEFAULT NULL,
  `application_deadline` date DEFAULT NULL,
  `posted_by` int(11) DEFAULT NULL,
  `posted_date` datetime DEFAULT current_timestamp(),
  `status` enum('draft','published','closed') DEFAULT 'published'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `jobs`
--

INSERT INTO `jobs` (`id`, `job_no`, `title`, `company_name`, `location`, `category`, `employment_type`, `salary_range`, `description`, `responsibilities`, `qualifications`, `application_deadline`, `posted_by`, `posted_date`, `status`) VALUES
(1, 'JOB-2026-001', 'Software Engineer', 'Tech Solutions Ltd.', 'Manila, Philippines', 'IT', 'full_time', '30,000-50,000 PHP', 'Develop and maintain web applications.', 'Write clean scalable code, participate in code reviews.', 'Bachelors in CS, 2+ yrs experience', '2026-04-30', 2, '2026-03-17 13:17:35', 'published'),
(2, 'JOB-2026-002', 'Graphic Designer', 'Creative Agency', 'Cebu, Philippines', 'Design', 'contractual', '15,000-25,000 PHP', 'Design marketing materials and digital graphics.', 'Proficient with Adobe Suite, strong portfolio.', 'Bachelors in Design or related field, 2+ yrs experience', '2026-05-15', 2, '2026-03-17 13:17:35', 'published'),
(3, 'VAC-2024-003', 'Housekeeping Staff', '', '', 'Housekeeping', 'full_time', '', 'Room cleaning and maintenance', '', '', '2024-02-10', 2, '2024-01-10 00:00:00', 'closed'),
(4, 'VAC-2024-002', 'Front Desk Receptionist', 'Umbrella', 'Quezon City', 'Front Desk', 'full_time', '₱18,000 - ₱25,000', 'Handle guest check-in/check-out and inquiries', '', '', '2026-04-01', 2, '2026-03-17 00:00:00', 'published'),
(5, 'VAC-2024-001', 'Head Chef', '', '', 'Kitchen', 'full_time', '', 'Lead kitchen operations and menu planning', '', '', '2024-02-05', 2, '2024-01-05 00:00:00', 'closed'),
(6, 'VAC-2026-004', 'Receptionist', 'Acme Corp', 'Quezon City', 'Front Desk', 'full_time', '₱18,000 - ₱25,000', 'apply please na kayo\r\n', 'Bachelor\'s Degree', 'Bachelor\'s Degree', '0000-00-00', 1, '2026-03-20 00:00:00', 'published');

-- --------------------------------------------------------

--
-- Table structure for table `job_applications`
--

CREATE TABLE `job_applications` (
  `id` int(11) NOT NULL,
  `job_id` int(11) NOT NULL,
  `applicant_name` varchar(150) NOT NULL,
  `email` varchar(150) NOT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `resume_filename` varchar(255) DEFAULT NULL,
  `cover_letter` text DEFAULT NULL,
  `submitted_at` datetime DEFAULT current_timestamp(),
  `status` enum('submitted','accepted','rejected') DEFAULT 'submitted'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `job_applications`
--

INSERT INTO `job_applications` (`id`, `job_id`, `applicant_name`, `email`, `phone`, `resume_filename`, `cover_letter`, `submitted_at`, `status`) VALUES
(1, 1, 'John Doe', 'john.doe@example.com', '09171234567', 'resume_john.pdf', 'I am excited to apply for this position.', '2026-03-17 13:17:35', 'submitted'),
(2, 1, 'Jane Smith', 'jane.smith@example.com', '09181234567', 'resume_jane.pdf', 'My skills are a strong match for the role.', '2026-03-17 13:17:35', 'submitted'),
(3, 1, 'natad', 'natad@gmail.com', '09657896541', NULL, 'fasfsada', '2026-03-17 23:47:54', 'submitted'),
(4, 6, 'Nico Gabule', 'nicogabule4@gmail.com', '0932657856', NULL, 'iloveyou', '2026-03-20 02:16:08', 'submitted');

-- --------------------------------------------------------

--
-- Table structure for table `job_positions`
--

CREATE TABLE `job_positions` (
  `id` int(11) NOT NULL,
  `title` varchar(100) NOT NULL,
  `department_id` int(11) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `is_critical` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `job_positions`
--

INSERT INTO `job_positions` (`id`, `title`, `department_id`, `description`, `is_critical`, `created_at`) VALUES
(1, 'Executive Chef', 1, 'Lead culinary operations', 1, '2026-03-15 06:35:32'),
(2, 'Sous Chef', 1, 'Assist executive chef', 0, '2026-03-15 06:35:32'),
(3, 'Front Desk Officer', 2, 'Guest check-in and out', 0, '2026-03-15 06:35:32'),
(4, 'Head of Housekeeping', 3, 'Manage housekeeping team', 1, '2026-03-15 06:35:32'),
(5, 'F&B Supervisor', 4, 'Supervise restaurant operations', 1, '2026-03-15 06:35:32'),
(6, 'HR Manager', 5, 'Manage HR operations', 1, '2026-03-15 06:35:32');

-- --------------------------------------------------------

--
-- Table structure for table `job_vacancies`
--

CREATE TABLE `job_vacancies` (
  `id` int(11) NOT NULL,
  `vacancy_no` varchar(20) NOT NULL,
  `job_title` varchar(100) NOT NULL,
  `company_name` varchar(150) NOT NULL DEFAULT '',
  `location` varchar(150) NOT NULL DEFAULT '',
  `department_id` int(11) DEFAULT NULL,
  `positions_available` int(11) DEFAULT 1,
  `job_description` text DEFAULT NULL,
  `requirements` text DEFAULT NULL,
  `salary_range` varchar(100) DEFAULT NULL,
  `employment_type` enum('full_time','part_time','contractual','seasonal') DEFAULT 'full_time',
  `posting_date` date DEFAULT NULL,
  `closing_date` date DEFAULT NULL,
  `status` enum('draft','pending_approval','approved','published','closed','cancelled') DEFAULT 'draft',
  `requested_by` int(11) DEFAULT NULL,
  `approved_by` int(11) DEFAULT NULL,
  `posted_on` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `job_vacancies`
--

INSERT INTO `job_vacancies` (`id`, `vacancy_no`, `job_title`, `company_name`, `location`, `department_id`, `positions_available`, `job_description`, `requirements`, `salary_range`, `employment_type`, `posting_date`, `closing_date`, `status`, `requested_by`, `approved_by`, `posted_on`, `created_at`, `updated_at`) VALUES
(1, 'VAC-2024-001', 'Head Chef', '', '', 1, 1, 'Lead kitchen operations and menu planning', NULL, NULL, 'full_time', '2024-01-05', '2024-02-05', 'closed', 2, NULL, NULL, '2026-03-17 05:17:35', '2026-03-17 07:11:30'),
(2, 'VAC-2024-002', 'Front Desk Receptionist', 'Umbrella', 'Quezon City', 2, 2, 'Handle guest check-in/check-out and inquiries', '', '₱18,000 - ₱25,000', 'full_time', '2026-03-17', '2026-04-01', 'published', 2, NULL, NULL, '2026-03-17 05:17:35', '2026-03-17 07:44:27'),
(3, 'VAC-2024-003', 'Housekeeping Staff', '', '', 3, 3, 'Room cleaning and maintenance', NULL, NULL, 'full_time', '2024-01-10', '2024-02-10', 'closed', 2, NULL, NULL, '2026-03-17 05:17:35', '2026-03-17 07:11:16'),
(4, 'VAC-2026-004', 'Receptionist', 'Acme Corp', 'Quezon City', 2, 1, 'apply please na kayo\r\n', 'Bachelor\'s Degree', '₱18,000 - ₱25,000', 'full_time', '2026-03-20', '0000-00-00', 'published', 1, NULL, NULL, '2026-03-19 18:15:04', '2026-03-19 18:15:04');

-- --------------------------------------------------------

--
-- Table structure for table `learning_assignments`
--

CREATE TABLE `learning_assignments` (
  `id` int(11) NOT NULL,
  `material_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `assigned_by` int(11) DEFAULT NULL,
  `assigned_date` datetime DEFAULT current_timestamp(),
  `due_date` date DEFAULT NULL,
  `is_mandatory` tinyint(1) DEFAULT 0,
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `learning_assignments`
--

INSERT INTO `learning_assignments` (`id`, `material_id`, `employee_id`, `assigned_by`, `assigned_date`, `due_date`, `is_mandatory`, `notes`) VALUES
(1, 0, 1, 1, '2026-03-18 01:22:13', NULL, 1, NULL),
(2, 0, 2, 1, '2026-03-18 01:22:13', NULL, 1, NULL),
(3, 0, 11, 1, '2026-03-18 01:22:13', NULL, 1, NULL),
(4, 0, 12, 1, '2026-03-18 01:22:13', NULL, 1, NULL),
(5, 0, 13, 1, '2026-03-18 01:22:13', NULL, 1, NULL),
(6, 0, 14, 1, '2026-03-18 01:22:13', NULL, 1, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `learning_categories`
--

CREATE TABLE `learning_categories` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `color` varchar(20) DEFAULT '#2563EB'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `learning_categories`
--

INSERT INTO `learning_categories` (`id`, `name`, `color`) VALUES
(1, 'Culinary', '#F59E0B'),
(2, 'Service', '#10B981'),
(3, 'Management', '#3B82F6'),
(4, 'Compliance', '#EF4444');

-- --------------------------------------------------------

--
-- Table structure for table `learning_competency_links`
--

CREATE TABLE `learning_competency_links` (
  `id` int(11) NOT NULL,
  `material_id` int(11) NOT NULL,
  `competency_id` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `learning_materials`
--

CREATE TABLE `learning_materials` (
  `id` int(11) NOT NULL,
  `category_id` int(11) DEFAULT NULL,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `type` enum('video','pdf','online_course','manual','quiz') NOT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `external_url` varchar(500) DEFAULT NULL,
  `duration_minutes` int(11) DEFAULT 0,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `file_name` varchar(255) DEFAULT NULL,
  `file_size` int(11) DEFAULT 0,
  `target_type` enum('all','department','position') DEFAULT 'all',
  `target_id` int(11) DEFAULT NULL,
  `is_mandatory` tinyint(1) DEFAULT 0,
  `is_published` tinyint(1) DEFAULT 1,
  `publish_date` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp(),
  `content_type` enum('video','pdf','document','course','manual','other') DEFAULT 'document'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `learning_materials`
--

INSERT INTO `learning_materials` (`id`, `category_id`, `title`, `description`, `type`, `file_path`, `external_url`, `duration_minutes`, `is_active`, `created_by`, `created_at`, `file_name`, `file_size`, `target_type`, `target_id`, `is_mandatory`, `is_published`, `publish_date`, `updated_at`, `content_type`) VALUES
(1, 1, 'Advanced Knife Skills', 'Master professional knife techniques', 'video', NULL, NULL, 45, 1, 1, '2026-03-15 06:35:32', NULL, 0, 'all', NULL, 0, 1, '2026-03-18 01:17:12', '2026-03-18 01:17:12', 'document'),
(2, 4, 'HACCP Fundamentals', 'Food safety and hygiene standards', 'pdf', NULL, NULL, 60, 1, 1, '2026-03-15 06:35:32', NULL, 0, 'all', NULL, 0, 1, '2026-03-18 01:17:12', '2026-03-18 01:17:12', 'document'),
(3, 3, 'Leadership Essentials', 'Core leadership competencies for supervisors', 'online_course', NULL, NULL, 120, 1, 1, '2026-03-15 06:35:32', NULL, 0, 'all', NULL, 0, 1, '2026-03-18 01:17:12', '2026-03-18 01:17:12', 'document'),
(4, 2, 'Guest Excellence Program', 'Delivering 5-star guest experiences', 'online_course', NULL, NULL, 90, 1, 1, '2026-03-15 06:35:32', NULL, 0, 'all', NULL, 0, 1, '2026-03-18 01:17:12', '2026-03-18 01:17:12', 'document'),
(5, 1, 'Menu Planning Guide', 'Seasonal menu development manual', 'manual', NULL, NULL, 30, 1, 1, '2026-03-15 06:35:32', NULL, 0, 'all', NULL, 0, 1, '2026-03-18 01:17:12', '2026-03-18 01:17:12', 'document'),
(0, 3, 'For safety', '', 'video', 'uploads/learning/1773768133_Roblox-2025-06-14T13_56_55.447Z.mp4', NULL, 0, 1, 1, '2026-03-17 17:22:13', 'Roblox-2025-06-14T13_56_55.447Z.mp4', 0, 'all', NULL, 1, 1, '2026-03-18 01:22:13', '2026-03-18 01:22:13', 'video'),
(0, 3, 'For safety', '', 'video', 'uploads/learning/1773768754_Roblox-2025-06-14T13_56_55.447Z.mp4', NULL, 0, 1, 1, '2026-03-17 17:32:34', 'Roblox-2025-06-14T13_56_55.447Z.mp4', 0, 'all', NULL, 1, 1, '2026-03-18 01:32:34', '2026-03-18 01:32:34', 'video'),
(0, 3, 'For safety', '', 'video', 'uploads/learning/1773768756_Roblox-2025-06-14T13_56_55.447Z.mp4', NULL, 0, 1, 1, '2026-03-17 17:32:36', 'Roblox-2025-06-14T13_56_55.447Z.mp4', 0, 'all', NULL, 1, 1, '2026-03-18 01:32:36', '2026-03-18 01:32:36', 'video'),
(0, 3, 'For safety', '', 'video', 'uploads/learning/1773769570_Roblox-2025-06-14T13_56_55.447Z.mp4', NULL, 0, 1, 1, '2026-03-17 17:46:10', 'Roblox-2025-06-14T13_56_55.447Z.mp4', 0, 'all', NULL, 1, 1, '2026-03-18 01:46:10', '2026-03-18 01:46:10', 'video'),
(0, 3, 'For safety', '', 'video', 'uploads/learning/1773769578_Roblox-2025-06-14T13_56_55.447Z.mp4', NULL, 0, 1, 1, '2026-03-17 17:46:18', 'Roblox-2025-06-14T13_56_55.447Z.mp4', 0, 'all', NULL, 1, 1, '2026-03-18 01:46:18', '2026-03-18 01:46:18', 'video'),
(0, 4, 'fire safety', '', 'video', 'uploads/learning/1773773639_ACTIVITY.docx', NULL, 0, 1, 1, '2026-03-17 18:53:59', 'ACTIVITY.docx', 19194, 'all', NULL, 1, 1, '2026-03-18 02:53:59', '2026-03-18 02:53:59', 'document'),
(0, 4, 'fire safety', '', 'video', 'uploads/learning/1773773651_ACTIVITY.docx', NULL, 0, 1, 1, '2026-03-17 18:54:11', 'ACTIVITY.docx', 19194, 'all', NULL, 1, 1, '2026-03-18 02:54:11', '2026-03-18 02:54:11', 'document');

-- --------------------------------------------------------

--
-- Table structure for table `learning_notifications`
--

CREATE TABLE `learning_notifications` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `material_id` int(11) DEFAULT NULL,
  `type` enum('new_assignment','mandatory_due','overdue','general') DEFAULT 'general',
  `message` text NOT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `learning_notifications`
--

INSERT INTO `learning_notifications` (`id`, `employee_id`, `material_id`, `type`, `message`, `is_read`, `created_at`) VALUES
(1, 1, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 1, '2026-03-18 01:32:34'),
(2, 2, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 0, '2026-03-18 01:32:34'),
(3, 11, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 0, '2026-03-18 01:32:34'),
(4, 12, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 0, '2026-03-18 01:32:34'),
(5, 13, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 0, '2026-03-18 01:32:34'),
(6, 14, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 0, '2026-03-18 01:32:34'),
(7, 1, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 1, '2026-03-18 01:32:36'),
(8, 2, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 0, '2026-03-18 01:32:36'),
(9, 11, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 0, '2026-03-18 01:32:36'),
(10, 12, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 0, '2026-03-18 01:32:36'),
(11, 13, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 0, '2026-03-18 01:32:36'),
(12, 14, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it as soon as possible.', 0, '2026-03-18 01:32:36'),
(13, 14, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it promptly.', 0, '2026-03-18 01:46:44'),
(14, 14, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it promptly.', 0, '2026-03-18 01:47:36'),
(15, 14, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Please complete it promptly.', 0, '2026-03-18 01:51:17'),
(16, 14, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Complete it promptly.', 0, '2026-03-18 02:12:59'),
(17, 14, 0, 'mandatory_due', '⚠ Mandatory training assigned: \"For safety\". Complete it promptly.', 0, '2026-03-18 02:31:13');

-- --------------------------------------------------------

--
-- Table structure for table `learning_programs`
--

CREATE TABLE `learning_programs` (
  `id` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL COMMENT 'Link to learning_categories',
  `type` enum('course','certification','workshop','on_the_job','seminar','e_learning') DEFAULT 'course',
  `competency_id` int(11) DEFAULT NULL,
  `target_level` enum('beginner','intermediate','advanced') NOT NULL DEFAULT 'intermediate',
  `passing_score` int(3) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `job_position_id` int(11) DEFAULT NULL,
  `is_mandatory` tinyint(1) DEFAULT 0,
  `is_certification` tinyint(1) DEFAULT 0,
  `certification_validity_months` int(11) DEFAULT NULL COMMENT 'How long cert is valid (months)',
  `target_competency_level` enum('beginner','intermediate','advanced') DEFAULT 'intermediate',
  `max_participants` int(11) DEFAULT 20,
  `cost` decimal(10,2) DEFAULT 0.00,
  `duration_days` int(11) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `learning_programs`
--

INSERT INTO `learning_programs` (`id`, `title`, `description`, `category_id`, `type`, `competency_id`, `target_level`, `passing_score`, `created_by`, `is_active`, `job_position_id`, `is_mandatory`, `is_certification`, `certification_validity_months`, `target_competency_level`, `max_participants`, `cost`, `duration_days`, `created_at`, `updated_at`) VALUES
(1, 'Food Safety Certification', 'Mandatory food safety training for all kitchen staff', NULL, 'course', 2, 'intermediate', NULL, NULL, 1, NULL, 1, 0, NULL, 'intermediate', 20, 0.00, 3, '2026-03-15 06:35:32', '2026-03-17 04:37:55'),
(2, 'Leadership Development Track', 'Prepare employees for supervisory roles', NULL, 'course', 3, 'intermediate', NULL, NULL, 1, NULL, 0, 0, NULL, 'intermediate', 20, 0.00, 7, '2026-03-15 06:35:32', '2026-03-17 04:37:55'),
(3, 'Guest Service Excellence', 'Elevate customer service standards', NULL, 'course', 5, 'intermediate', NULL, NULL, 1, NULL, 0, 0, NULL, 'intermediate', 20, 0.00, 2, '2026-03-15 06:35:32', '2026-03-17 04:37:55');

-- --------------------------------------------------------

--
-- Table structure for table `learning_program_competencies`
--

CREATE TABLE `learning_program_competencies` (
  `id` int(11) NOT NULL,
  `program_id` int(11) NOT NULL,
  `competency_id` int(11) NOT NULL,
  `target_level` enum('beginner','intermediate','advanced') DEFAULT 'intermediate',
  `is_primary` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Many-to-many: learning programs to competencies';

--
-- Dumping data for table `learning_program_competencies`
--

INSERT INTO `learning_program_competencies` (`id`, `program_id`, `competency_id`, `target_level`, `is_primary`) VALUES
(1, 1, 2, 'advanced', 1),
(2, 2, 3, 'intermediate', 1),
(3, 3, 5, 'advanced', 1),
(4, 3, 4, 'intermediate', 0);

-- --------------------------------------------------------

--
-- Table structure for table `learning_progress`
--

CREATE TABLE `learning_progress` (
  `id` int(11) NOT NULL,
  `material_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `status` enum('not_started','in_progress','completed') DEFAULT 'not_started',
  `progress_pct` int(11) DEFAULT 0,
  `started_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `last_accessed` datetime DEFAULT NULL,
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `learning_progress`
--

INSERT INTO `learning_progress` (`id`, `material_id`, `employee_id`, `status`, `progress_pct`, `started_at`, `completed_at`, `last_accessed`, `notes`) VALUES
(1, 0, 1, 'not_started', 0, NULL, NULL, NULL, NULL),
(2, 0, 2, 'not_started', 0, NULL, NULL, NULL, NULL),
(3, 0, 11, 'in_progress', 50, '2026-03-18 02:42:01', NULL, '2026-03-18 02:42:01', NULL),
(4, 0, 12, 'not_started', 0, NULL, NULL, NULL, NULL),
(5, 0, 13, 'not_started', 0, NULL, NULL, NULL, NULL),
(6, 0, 14, 'not_started', 0, NULL, NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `leave_balances`
--

CREATE TABLE `leave_balances` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `leave_type_id` int(11) NOT NULL,
  `year` year(4) NOT NULL,
  `total_days` int(11) DEFAULT 0,
  `used_days` decimal(4,1) DEFAULT 0.0,
  `remaining_days` decimal(4,1) DEFAULT 0.0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `pending_days` decimal(4,1) DEFAULT 0.0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `leave_balances`
--

INSERT INTO `leave_balances` (`id`, `employee_id`, `leave_type_id`, `year`, `total_days`, `used_days`, `remaining_days`, `updated_at`, `pending_days`) VALUES
(1, 1, 1, '2026', 15, 2.0, 13.0, '2026-03-17 05:46:49', 0.0),
(2, 1, 2, '2026', 15, 1.0, 14.0, '2026-03-17 05:46:49', 0.0);

-- --------------------------------------------------------

--
-- Table structure for table `leave_policies`
--

CREATE TABLE `leave_policies` (
  `id` int(11) NOT NULL,
  `leave_type_id` int(11) NOT NULL,
  `min_days_notice` int(11) DEFAULT 0,
  `max_consecutive_days` int(11) DEFAULT NULL,
  `allow_half_day` tinyint(1) DEFAULT 0,
  `require_attachment` tinyint(1) DEFAULT 0,
  `carry_over` tinyint(1) DEFAULT 0,
  `carry_over_max_days` decimal(5,2) DEFAULT 0.00,
  `updated_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `leave_requests`
--

CREATE TABLE `leave_requests` (
  `id` int(11) NOT NULL,
  `request_no` varchar(20) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `leave_type_id` int(11) NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `total_days` decimal(4,1) NOT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('pending','manager_approved','approved','rejected','cancelled') DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `hr_remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `attachment_path` varchar(500) DEFAULT NULL,
  `manager_id` int(11) DEFAULT NULL,
  `manager_action` varchar(20) DEFAULT NULL,
  `manager_note` text DEFAULT NULL,
  `manager_acted_at` datetime DEFAULT NULL,
  `hr_id` int(11) DEFAULT NULL,
  `hr_action` varchar(20) DEFAULT NULL,
  `hr_note` text DEFAULT NULL,
  `hr_acted_at` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `leave_requests`
--

INSERT INTO `leave_requests` (`id`, `request_no`, `employee_id`, `leave_type_id`, `start_date`, `end_date`, `total_days`, `reason`, `status`, `reviewed_by`, `reviewed_at`, `hr_remarks`, `created_at`, `attachment_path`, `manager_id`, `manager_action`, `manager_note`, `manager_acted_at`, `hr_id`, `hr_action`, `hr_note`, `hr_acted_at`, `updated_at`) VALUES
(1, 'LV-2026-001', 14, 3, '2026-03-19', '2026-03-20', 2.0, 'sick', 'manager_approved', NULL, NULL, NULL, '2026-03-19 08:27:02', NULL, 1, 'approved', '', '2026-03-19 10:23:18', NULL, NULL, NULL, NULL, '2026-03-20 13:40:18');

-- --------------------------------------------------------

--
-- Table structure for table `leave_types`
--

CREATE TABLE `leave_types` (
  `id` int(11) NOT NULL,
  `type_name` varchar(100) NOT NULL,
  `days_per_year` int(11) DEFAULT 0,
  `is_paid` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `name` varchar(100) GENERATED ALWAYS AS (`type_name`) STORED COMMENT 'HR3 compatibility alias for type_name',
  `code` varchar(10) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `requires_docs` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `leave_types`
--

INSERT INTO `leave_types` (`id`, `type_name`, `days_per_year`, `is_paid`, `created_at`, `code`, `is_active`, `requires_docs`) VALUES
(1, 'Vacation Leave', 15, 1, '2026-03-17 05:46:49', 'VACA', 1, 0),
(2, 'Sick Leave', 15, 1, '2026-03-17 05:46:49', 'SICK', 1, 0),
(3, 'Emergency Leave', 3, 1, '2026-03-17 05:46:49', 'EMER', 1, 0),
(4, 'Maternity Leave', 105, 1, '2026-03-17 05:46:49', 'MATE', 1, 0),
(5, 'Paternity Leave', 7, 1, '2026-03-17 05:46:49', 'PATE', 1, 0),
(6, 'Unpaid Leave', 0, 0, '2026-03-17 05:46:49', 'UNPA', 1, 0),
(7, '', 15, 1, '2026-03-19 09:22:39', 'VL', 1, 0),
(8, '', 15, 1, '2026-03-19 09:22:39', 'SL', 1, 1),
(9, '', 5, 1, '2026-03-19 09:22:39', 'EL', 1, 0),
(10, '', 105, 1, '2026-03-19 09:22:39', 'ML', 1, 1),
(11, '', 7, 1, '2026-03-19 09:22:39', 'PL', 1, 1),
(12, '', 7, 1, '2026-03-19 09:22:39', 'SPL', 1, 1),
(13, '', 5, 1, '2026-03-19 09:22:39', 'SIL', 1, 0),
(14, '', 0, 0, '2026-03-19 09:22:39', 'UL', 1, 0);

-- --------------------------------------------------------

--
-- Table structure for table `manager_feedback`
--

CREATE TABLE `manager_feedback` (
  `feedback_id` int(11) NOT NULL,
  `evaluation_id` int(11) NOT NULL,
  `manager_id` int(11) NOT NULL,
  `criteria_id` int(11) NOT NULL,
  `rating` decimal(4,2) DEFAULT 0.00,
  `comments` text DEFAULT NULL,
  `improvement_suggestions` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `manager_feedback`
--

INSERT INTO `manager_feedback` (`feedback_id`, `evaluation_id`, `manager_id`, `criteria_id`, `rating`, `comments`, `improvement_suggestions`, `created_at`) VALUES
(1, 1, 1, 1, 10.00, '', '', '2026-03-18 00:17:31'),
(2, 1, 1, 2, 10.00, '', '', '2026-03-18 00:17:31'),
(3, 1, 1, 3, 10.00, '', '', '2026-03-18 00:17:31'),
(4, 1, 1, 4, 10.00, '', '', '2026-03-18 00:17:31'),
(5, 1, 1, 5, 10.00, '', '', '2026-03-18 00:17:31'),
(6, 1, 1, 6, 10.00, '', '', '2026-03-18 00:17:31');

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `type` varchar(50) DEFAULT NULL,
  `title` varchar(200) NOT NULL,
  `message` text DEFAULT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `link` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`id`, `employee_id`, `type`, `title`, `message`, `is_read`, `link`, `created_at`) VALUES
(1, 4, 'training', 'Training Nomination', 'You have been nominated for: Supervisory Skills Workshop', 0, NULL, '2026-03-17 05:22:06'),
(0, 18, 'claim_update', 'Claim Approved by Manager', 'Your Communication claim of ₱1,000.00 was approved by your manager. Pending Finance/HR review.', 1, 'modules/claims.php?claim=1', '2026-03-20 05:51:52'),
(0, 18, 'claim_approved', 'Claim Fully Approved', 'Your Communication claim of ₱1,000.00 has been fully approved and queued for reimbursement.', 1, 'modules/claims.php?claim=1', '2026-03-20 05:52:35'),
(0, 18, 'claim_paid', 'Claim Reimbursed', 'Your Communication claim of ₱1,000.00 has been reimbursed via bank transfer.', 1, 'modules/claims.php?claim=1', '2026-03-20 05:52:44'),
(0, 18, 'claim_update', 'Claim Approved by Manager', 'Your Transportation claim of ₱4,000.00 was approved by your manager. Pending Finance/HR review.', 1, 'modules/claims.php', '2026-03-20 06:29:51'),
(0, 18, 'claim_update', 'Claim Approved by Manager', 'Your Communication claim of ₱1,000.00 was approved by your manager. Pending Finance/HR review.', 1, 'modules/claims.php', '2026-03-20 06:43:02'),
(0, 18, 'claim_approved', 'Claim Fully Approved', 'Your Communication claim of ₱1,000.00 has been fully approved and queued for reimbursement.', 1, 'modules/claims.php', '2026-03-20 06:43:34'),
(0, 18, 'claim_paid', 'Claim Reimbursed', 'Your Communication claim of ₱1,000.00 has been reimbursed via bank transfer.', 1, 'modules/claims.php', '2026-03-20 06:43:39');

-- --------------------------------------------------------

--
-- Table structure for table `onboarding_records`
--

CREATE TABLE `onboarding_records` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `offer_sent_date` date DEFAULT NULL,
  `offer_accepted_date` date DEFAULT NULL,
  `employee_record_created` tinyint(1) DEFAULT 0,
  `documents_submitted` tinyint(1) DEFAULT 0,
  `document_list` text DEFAULT NULL,
  `system_account_created` tinyint(1) DEFAULT 0,
  `id_card_issued` tinyint(1) DEFAULT 0,
  `department_assigned` tinyint(1) DEFAULT 0,
  `orientation_completed` tinyint(1) DEFAULT 0,
  `training_scheduled` tinyint(1) DEFAULT 0,
  `onboarding_status` enum('in_progress','completed') DEFAULT 'in_progress',
  `notes` text DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `onboarding_records`
--

INSERT INTO `onboarding_records` (`id`, `employee_id`, `offer_sent_date`, `offer_accepted_date`, `employee_record_created`, `documents_submitted`, `document_list`, `system_account_created`, `id_card_issued`, `department_assigned`, `orientation_completed`, `training_scheduled`, `onboarding_status`, `notes`, `completed_at`, `created_at`, `updated_at`) VALUES
(1, 1, '2024-01-25', '2024-01-26', 1, 1, '', 1, 1, 1, 1, 1, 'completed', '', '2026-03-17 14:33:48', '2026-03-17 05:17:35', '2026-03-17 06:33:48'),
(3, 14, '2026-03-17', '0000-00-00', 0, 0, '', 1, 0, 0, 0, 0, 'in_progress', '', NULL, '2026-03-17 15:53:05', '2026-03-19 16:40:40'),
(4, 18, '2026-03-19', '0000-00-00', 0, 0, '', 1, 0, 1, 0, 0, 'in_progress', '', NULL, '2026-03-19 18:17:28', '2026-03-19 18:17:44');

--
-- Triggers `onboarding_records`
--
DELIMITER $$
CREATE TRIGGER `after_onboarding_complete` AFTER UPDATE ON `onboarding_records` FOR EACH ROW BEGIN
    IF NEW.onboarding_status = 'completed' AND OLD.onboarding_status != 'completed' THEN
        CALL generate_ess_account(NEW.employee_id);
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `onboarding_tasks`
--

CREATE TABLE `onboarding_tasks` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `task_key` varchar(80) NOT NULL,
  `task_label` varchar(255) NOT NULL,
  `task_description` text DEFAULT NULL,
  `is_completed` tinyint(1) DEFAULT 0,
  `completed_at` datetime DEFAULT NULL,
  `completed_by` varchar(100) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `sort_order` int(11) DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `onboarding_tasks`
--

INSERT INTO `onboarding_tasks` (`id`, `employee_id`, `task_key`, `task_label`, `task_description`, `is_completed`, `completed_at`, `completed_by`, `due_date`, `sort_order`, `created_at`) VALUES
(1, 1, 'account_activation', 'Account Activation', 'Employee activates ESS portal account and changes temporary password.', 0, NULL, NULL, NULL, 1, '2026-03-17 23:08:25'),
(2, 1, 'orientation', 'Orientation', 'HR orientation session completed.', 0, NULL, NULL, NULL, 2, '2026-03-17 23:08:25'),
(3, 1, 'policy_agreement', 'Policy Agreement', 'Employee reads and signs company policies and code of conduct.', 0, NULL, NULL, NULL, 3, '2026-03-17 23:08:25'),
(4, 1, 'profile_completion', 'Profile Completion', 'Employee completes their profile in the ESS portal.', 0, NULL, NULL, NULL, 4, '2026-03-17 23:08:25'),
(5, 1, 'document_submission', 'Document Submission', 'Employee submits all required government and company documents.', 0, NULL, NULL, NULL, 5, '2026-03-17 23:08:25'),
(6, 1, 'dept_introduction', 'Department Introduction', 'Employee is introduced to department head and team members.', 0, NULL, NULL, NULL, 6, '2026-03-17 23:08:25'),
(7, 1, 'training_completion', 'Training Completion', 'Required training modules completed.', 0, NULL, NULL, NULL, 7, '2026-03-17 23:08:25'),
(15, 14, 'account_activation', 'Account Activation', 'Employee activates ESS portal account and changes temporary password.', 0, NULL, NULL, NULL, 1, '2026-03-17 23:53:05'),
(16, 14, 'orientation', 'Orientation', 'HR orientation session completed.', 0, NULL, NULL, NULL, 2, '2026-03-17 23:53:05'),
(17, 14, 'policy_agreement', 'Policy Agreement', 'Employee reads and signs company policies and code of conduct.', 0, NULL, NULL, NULL, 3, '2026-03-17 23:53:05'),
(18, 14, 'profile_completion', 'Profile Completion', 'Employee completes their profile in the ESS portal.', 0, NULL, NULL, NULL, 4, '2026-03-17 23:53:05'),
(19, 14, 'document_submission', 'Document Submission', 'Employee submits all required government and company documents.', 0, NULL, NULL, NULL, 5, '2026-03-17 23:53:05'),
(20, 14, 'dept_introduction', 'Department Introduction', 'Employee is introduced to department head and team members.', 0, NULL, NULL, NULL, 6, '2026-03-17 23:53:05'),
(21, 14, 'training_completion', 'Training Completion', 'Required training modules completed.', 0, NULL, NULL, NULL, 7, '2026-03-17 23:53:06'),
(22, 18, 'account_activation', 'Account Activation', 'Employee activates ESS portal account and changes temporary password.', 1, '2026-03-20 03:50:45', 'HR', NULL, 1, '2026-03-20 02:17:28'),
(23, 18, 'orientation', 'Orientation', 'HR orientation session completed.', 1, '2026-03-20 03:50:42', 'HR', NULL, 2, '2026-03-20 02:17:28'),
(24, 18, 'policy_agreement', 'Policy Agreement', 'Employee reads and signs company policies and code of conduct.', 1, '2026-03-20 03:50:48', 'HR', NULL, 3, '2026-03-20 02:17:28'),
(25, 18, 'profile_completion', 'Profile Completion', 'Employee completes their profile in the ESS portal.', 1, '2026-03-20 03:50:50', 'HR', NULL, 4, '2026-03-20 02:17:28'),
(26, 18, 'document_submission', 'Document Submission', 'Employee submits all required government and company documents.', 1, '2026-03-20 03:50:53', 'HR', NULL, 5, '2026-03-20 02:17:28'),
(27, 18, 'dept_introduction', 'Department Introduction', 'Employee is introduced to department head and team members.', 1, '2026-03-20 03:50:55', 'HR', NULL, 6, '2026-03-20 02:17:28'),
(28, 18, 'training_completion', 'Training Completion', 'Required training modules completed.', 1, '2026-03-20 03:50:58', 'HR', NULL, 7, '2026-03-20 02:17:28');

-- --------------------------------------------------------

--
-- Table structure for table `payroll`
--

CREATE TABLE `payroll` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `basic_salary` decimal(12,2) NOT NULL,
  `overtime_pay` decimal(12,2) DEFAULT 0.00,
  `bonus` decimal(12,2) DEFAULT 0.00,
  `allowances` decimal(12,2) DEFAULT 0.00,
  `tax_deduction` decimal(12,2) DEFAULT 0.00,
  `sss_deduction` decimal(12,2) DEFAULT 0.00,
  `philhealth_deduction` decimal(12,2) DEFAULT 0.00,
  `pagibig_deduction` decimal(12,2) DEFAULT 0.00,
  `other_deductions` decimal(12,2) DEFAULT 0.00,
  `net_pay` decimal(12,2) NOT NULL,
  `status` enum('Draft','Processing','Released') DEFAULT 'Draft',
  `processed_by` int(11) DEFAULT NULL,
  `processed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payroll_data`
--

CREATE TABLE `payroll_data` (
  `id` int(11) NOT NULL,
  `payroll_period_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `work_hours` decimal(8,4) DEFAULT 0.0000,
  `ot_hours` decimal(8,4) DEFAULT 0.0000,
  `late_deduct_mins` int(11) DEFAULT 0,
  `undertime_mins` int(11) DEFAULT 0,
  `leave_days` decimal(5,2) DEFAULT 0.00,
  `leave_paid_days` decimal(5,2) DEFAULT 0.00,
  `claims_amount` decimal(12,2) DEFAULT 0.00,
  `status` enum('draft','final') DEFAULT 'draft',
  `synced_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payroll_periods`
--

CREATE TABLE `payroll_periods` (
  `id` int(11) NOT NULL,
  `period_label` varchar(100) NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `pay_date` date NOT NULL,
  `status` enum('draft','finalized','paid') DEFAULT 'draft',
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payroll_records`
--

CREATE TABLE `payroll_records` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `pay_period_start` date NOT NULL,
  `pay_period_end` date NOT NULL,
  `basic_pay` decimal(10,2) DEFAULT 0.00,
  `allowances` decimal(10,2) DEFAULT 0.00,
  `overtime_pay` decimal(10,2) DEFAULT 0.00,
  `deductions` decimal(10,2) DEFAULT 0.00,
  `net_pay` decimal(10,2) DEFAULT 0.00,
  `status` enum('draft','released') DEFAULT 'draft',
  `released_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `payslips`
--

CREATE TABLE `payslips` (
  `id` int(11) NOT NULL,
  `payslip_no` varchar(30) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `period_id` int(11) NOT NULL,
  `basic_pay` decimal(12,2) DEFAULT 0.00,
  `overtime_pay` decimal(10,2) DEFAULT 0.00,
  `allowances` decimal(10,2) DEFAULT 0.00,
  `bonuses` decimal(10,2) DEFAULT 0.00,
  `gross_pay` decimal(12,2) DEFAULT 0.00,
  `sss_contribution` decimal(10,2) DEFAULT 0.00,
  `philhealth` decimal(10,2) DEFAULT 0.00,
  `pagibig` decimal(10,2) DEFAULT 0.00,
  `tax` decimal(10,2) DEFAULT 0.00,
  `other_deductions` decimal(10,2) DEFAULT 0.00,
  `total_deductions` decimal(12,2) DEFAULT 0.00,
  `net_pay` decimal(12,2) DEFAULT 0.00,
  `remarks` text DEFAULT NULL,
  `generated_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `performance_decisions`
--

CREATE TABLE `performance_decisions` (
  `decision_id` int(11) NOT NULL,
  `evaluation_id` int(11) NOT NULL,
  `decided_by` int(11) DEFAULT NULL,
  `decision` enum('regularization','extend_probation','termination','pending') DEFAULT 'pending',
  `decision_date` date DEFAULT NULL,
  `effective_date` date DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `performance_evaluations`
--

CREATE TABLE `performance_evaluations` (
  `evaluation_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `evaluation_period` enum('30_day','60_day','90_day','6_month','annual') DEFAULT '90_day',
  `evaluation_date` date DEFAULT NULL,
  `overall_score` decimal(4,2) DEFAULT 0.00,
  `evaluation_status` enum('pending','in_progress','completed','cancelled') DEFAULT 'pending',
  `review_no` varchar(30) DEFAULT NULL,
  `probation_start` date DEFAULT NULL,
  `probation_end` date DEFAULT NULL,
  `probation_months` int(11) DEFAULT 3,
  `decision` enum('pending','regularization','extend_probation','termination') DEFAULT 'pending',
  `decision_date` date DEFAULT NULL,
  `hr_notes` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `auto_created` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `performance_evaluations`
--

INSERT INTO `performance_evaluations` (`evaluation_id`, `employee_id`, `evaluation_period`, `evaluation_date`, `overall_score`, `evaluation_status`, `review_no`, `probation_start`, `probation_end`, `probation_months`, `decision`, `decision_date`, `hr_notes`, `created_at`, `auto_created`) VALUES
(1, 14, '30_day', '2026-03-17', 10.00, 'in_progress', 'EVAL-2026-6605', '2026-03-17', '2026-04-25', 1, 'regularization', NULL, '', '2026-03-18 00:17:03', 0);

-- --------------------------------------------------------

--
-- Table structure for table `performance_reviews`
--

CREATE TABLE `performance_reviews` (
  `id` int(11) NOT NULL,
  `review_no` varchar(20) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `reviewer_id` int(11) DEFAULT NULL,
  `probation_start` date NOT NULL,
  `probation_end` date NOT NULL,
  `probation_months` int(11) DEFAULT 3,
  `attendance_score` decimal(3,1) DEFAULT 0.0,
  `service_quality_score` decimal(3,1) DEFAULT 0.0,
  `teamwork_score` decimal(3,1) DEFAULT 0.0,
  `overall_score` decimal(4,2) DEFAULT 0.00,
  `supervisor_comments` text DEFAULT NULL,
  `decision` enum('regularization','extend_probation','termination','pending') DEFAULT 'pending',
  `decision_date` date DEFAULT NULL,
  `review_status` enum('ongoing','completed') DEFAULT 'ongoing',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `performance_reviews`
--

INSERT INTO `performance_reviews` (`id`, `review_no`, `employee_id`, `reviewer_id`, `probation_start`, `probation_end`, `probation_months`, `attendance_score`, `service_quality_score`, `teamwork_score`, `overall_score`, `supervisor_comments`, `decision`, `decision_date`, `review_status`, `created_at`, `updated_at`) VALUES
(1, 'REV-2024-001', 1, 3, '2024-02-01', '2024-05-01', 3, 8.5, 9.0, 8.0, 8.50, 'Excellent performance, very reliable and punctual.', 'regularization', NULL, 'completed', '2026-03-17 05:17:35', '2026-03-17 05:17:35');

-- --------------------------------------------------------

--
-- Table structure for table `positions`
--

CREATE TABLE `positions` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `dept_id` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `positions`
--

INSERT INTO `positions` (`id`, `name`, `dept_id`, `created_at`) VALUES
(1, 'HR Manager', 1, '2026-03-19 17:22:39'),
(2, 'Supervisor', 2, '2026-03-19 17:22:39'),
(3, 'Staff', 2, '2026-03-19 17:22:39');

-- --------------------------------------------------------

--
-- Table structure for table `position_competencies`
--

CREATE TABLE `position_competencies` (
  `id` int(11) NOT NULL,
  `job_position_id` int(11) NOT NULL,
  `competency_id` int(11) NOT NULL,
  `required_level` enum('beginner','intermediate','advanced') NOT NULL,
  `is_mandatory` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `position_competencies`
--

INSERT INTO `position_competencies` (`id`, `job_position_id`, `competency_id`, `required_level`, `is_mandatory`) VALUES
(1, 1, 1, 'advanced', 1),
(2, 1, 2, 'advanced', 1),
(3, 1, 3, 'advanced', 1),
(4, 1, 6, 'intermediate', 1),
(5, 2, 1, 'intermediate', 1),
(6, 2, 2, 'advanced', 1),
(7, 3, 4, 'advanced', 1),
(8, 3, 5, 'advanced', 1),
(9, 5, 3, 'intermediate', 1),
(10, 5, 5, 'advanced', 1),
(11, 5, 4, 'intermediate', 1),
(12, 1, 4, 'beginner', 1),
(0, 6, 3, 'advanced', 1);

-- --------------------------------------------------------

--
-- Table structure for table `program_materials`
--

CREATE TABLE `program_materials` (
  `id` int(11) NOT NULL,
  `program_id` int(11) NOT NULL,
  `material_id` int(11) NOT NULL,
  `sequence_order` int(11) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `promotion_requirements`
--

CREATE TABLE `promotion_requirements` (
  `id` int(11) NOT NULL,
  `target_position_id` int(11) NOT NULL COMMENT 'The role to be promoted TO',
  `source_position_id` int(11) DEFAULT NULL COMMENT 'The role being promoted FROM (NULL = any)',
  `requirement_type` enum('competency','certification','training','experience_years','performance_score') NOT NULL,
  `competency_id` int(11) DEFAULT NULL,
  `required_competency_level` enum('beginner','intermediate','advanced') DEFAULT NULL,
  `training_id` int(11) DEFAULT NULL COMMENT 'Required training completion',
  `program_id` int(11) DEFAULT NULL COMMENT 'Required learning program completion',
  `certification_title` varchar(200) DEFAULT NULL COMMENT 'Required certification name',
  `min_experience_years` decimal(4,1) DEFAULT NULL,
  `min_performance_score` decimal(5,2) DEFAULT NULL,
  `is_mandatory` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Requirements for promotion to a target role (Step 5)';

-- --------------------------------------------------------

--
-- Table structure for table `qr_codes`
--

CREATE TABLE `qr_codes` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `qr_data` varchar(255) NOT NULL,
  `generated_date` date DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `qr_tokens`
--

CREATE TABLE `qr_tokens` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `token` varchar(255) NOT NULL,
  `valid_date` date NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `recognition_nominations`
--

CREATE TABLE `recognition_nominations` (
  `id` int(11) NOT NULL,
  `nomination_no` varchar(20) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `nominated_by` int(11) NOT NULL,
  `award_type` enum('employee_of_month','best_service','teamwork_award','excellence_award','custom') DEFAULT 'employee_of_month',
  `custom_award_name` varchar(100) DEFAULT NULL,
  `nomination_reason` text NOT NULL,
  `nomination_date` date NOT NULL,
  `review_status` enum('pending','approved','rejected') DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_date` date DEFAULT NULL,
  `hr_comments` text DEFAULT NULL,
  `reward_type` varchar(100) DEFAULT NULL,
  `reward_certificate` tinyint(1) DEFAULT 0,
  `reward_bonus` decimal(10,2) DEFAULT 0.00,
  `reward_incentive` text DEFAULT NULL,
  `announcement_date` date DEFAULT NULL,
  `announcement_done` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `recognition_nominations`
--

INSERT INTO `recognition_nominations` (`id`, `nomination_no`, `employee_id`, `nominated_by`, `award_type`, `custom_award_name`, `nomination_reason`, `nomination_date`, `review_status`, `reviewed_by`, `reviewed_date`, `hr_comments`, `reward_type`, `reward_certificate`, `reward_bonus`, `reward_incentive`, `announcement_date`, `announcement_done`, `created_at`, `updated_at`) VALUES
(1, 'NOM-2024-001', 1, 3, 'employee_of_month', NULL, 'Consistently excellent service and positive attitude.', '2024-03-01', 'approved', 2, '2024-03-03', NULL, NULL, 1, 500.00, NULL, NULL, 1, '2026-03-17 05:17:35', '2026-03-17 05:17:35');

-- --------------------------------------------------------

--
-- Table structure for table `recruitment_candidates`
--

CREATE TABLE `recruitment_candidates` (
  `candidate_id` int(11) NOT NULL,
  `applicant_id` int(11) NOT NULL,
  `position_applied` varchar(150) DEFAULT NULL,
  `recruitment_stage` enum('imported','screening','interview_scheduled','interview_done','final_review','offer','hired','rejected','talent_pool') DEFAULT 'imported',
  `recruiter_id` int(11) DEFAULT NULL,
  `status_updated_date` datetime DEFAULT current_timestamp(),
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `recruitment_candidates`
--

INSERT INTO `recruitment_candidates` (`candidate_id`, `applicant_id`, `position_applied`, `recruitment_stage`, `recruiter_id`, `status_updated_date`, `created_at`) VALUES
(1, 7, 'Software Engineer', 'hired', NULL, '2026-03-17 23:51:45', '2026-03-17 23:50:08'),
(2, 8, 'Receptionist', 'hired', NULL, '2026-03-20 02:17:19', '2026-03-20 02:16:32');

-- --------------------------------------------------------

--
-- Table structure for table `recruitment_notes`
--

CREATE TABLE `recruitment_notes` (
  `note_id` int(11) NOT NULL,
  `candidate_id` int(11) NOT NULL,
  `note_text` text NOT NULL,
  `created_by` varchar(150) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `recruitment_notes`
--

INSERT INTO `recruitment_notes` (`note_id`, `candidate_id`, `note_text`, `created_by`, `created_at`) VALUES
(1, 2, 'hadfadgaddafs', 'manager', '2026-03-20 02:16:56');

-- --------------------------------------------------------

--
-- Table structure for table `recruitment_pipeline`
--

CREATE TABLE `recruitment_pipeline` (
  `id` int(11) NOT NULL,
  `vacancy_id` int(11) NOT NULL,
  `applicant_id` int(11) NOT NULL,
  `stage` enum('applied','screened','interviewed','selected','rejected') DEFAULT 'applied',
  `stage_date` datetime DEFAULT current_timestamp(),
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `recruitment_status_history`
--

CREATE TABLE `recruitment_status_history` (
  `history_id` int(11) NOT NULL,
  `candidate_id` int(11) NOT NULL,
  `stage_from` varchar(80) DEFAULT NULL,
  `stage_to` varchar(80) DEFAULT NULL,
  `changed_by` varchar(150) DEFAULT NULL,
  `changed_at` datetime DEFAULT current_timestamp(),
  `remarks` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `recruitment_status_history`
--

INSERT INTO `recruitment_status_history` (`history_id`, `candidate_id`, `stage_from`, `stage_to`, `changed_by`, `changed_at`, `remarks`) VALUES
(1, 1, '', 'imported', 'System', '2026-03-17 23:50:08', 'Imported from Applicant Management'),
(2, 1, 'imported', 'interview_scheduled', 'khgvfjkh', '2026-03-17 23:50:21', ''),
(3, 1, 'interview_scheduled', 'interview_done', 'szaxczxc', '2026-03-17 23:51:33', 'Overall score: 10/10'),
(4, 1, 'interview_done', 'hired', 'oojug', '2026-03-17 23:51:45', ''),
(5, 2, '', 'imported', 'System', '2026-03-20 02:16:32', 'Imported from Applicant Management'),
(6, 2, 'imported', 'interview_scheduled', 'manager', '2026-03-20 02:16:56', 'hadfadgaddafs'),
(7, 2, 'interview_scheduled', 'interview_done', 'manager', '2026-03-20 02:17:08', 'Overall score: 8.75/10'),
(8, 2, 'interview_done', 'hired', 'manager', '2026-03-20 02:17:19', 'goods');

-- --------------------------------------------------------

--
-- Table structure for table `roles`
--

CREATE TABLE `roles` (
  `role_id` int(10) UNSIGNED NOT NULL,
  `role_name` varchar(100) NOT NULL,
  `department` varchar(100) NOT NULL COMMENT 'e.g. Front Office, F&B, Kitchen',
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Job roles (Waiter, Chef, Front Desk, etc.)';

-- --------------------------------------------------------

--
-- Table structure for table `schedules`
--

CREATE TABLE `schedules` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `shift_id` int(11) DEFAULT NULL,
  `work_date` date NOT NULL,
  `is_rest_day` tinyint(1) DEFAULT 0,
  `notes` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `is_published` tinyint(1) DEFAULT 0,
  `published_at` datetime DEFAULT NULL,
  `conflict_flag` tinyint(1) DEFAULT 0,
  `conflict_reason` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `schedules`
--

INSERT INTO `schedules` (`id`, `employee_id`, `shift_id`, `work_date`, `is_rest_day`, `notes`, `created_by`, `created_at`, `is_published`, `published_at`, `conflict_flag`, `conflict_reason`) VALUES
(1, 18, 2, '2026-03-20', 0, NULL, NULL, '2026-03-20 13:38:21', 0, NULL, 0, NULL),
(2, 18, NULL, '2026-03-21', 1, NULL, NULL, '2026-03-20 13:38:21', 0, NULL, 0, NULL),
(3, 18, NULL, '2026-03-22', 1, NULL, NULL, '2026-03-20 13:38:21', 0, NULL, 0, NULL),
(4, 18, NULL, '2026-03-23', 1, NULL, NULL, '2026-03-20 13:38:21', 0, NULL, 0, NULL),
(5, 18, NULL, '2026-03-24', 1, NULL, NULL, '2026-03-20 13:38:21', 0, NULL, 0, NULL),
(6, 18, NULL, '2026-03-25', 1, NULL, NULL, '2026-03-20 13:38:21', 0, NULL, 0, NULL),
(7, 18, 2, '2026-03-26', 0, NULL, NULL, '2026-03-20 13:38:21', 0, NULL, 0, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `schedule_requests`
--

CREATE TABLE `schedule_requests` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `request_type` enum('shift_swap','schedule_change') DEFAULT 'schedule_change',
  `sched_date` date NOT NULL,
  `current_shift_id` int(11) DEFAULT NULL,
  `requested_date` date DEFAULT NULL,
  `requested_shift_id` int(11) DEFAULT NULL,
  `swap_with_employee_id` int(11) DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `manager_id` int(11) DEFAULT NULL,
  `manager_note` text DEFAULT NULL,
  `manager_acted_at` datetime DEFAULT NULL,
  `hr_id` int(11) DEFAULT NULL,
  `hr_note` text DEFAULT NULL,
  `hr_acted_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `self_assessments`
--

CREATE TABLE `self_assessments` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `assessment_period` varchar(20) DEFAULT NULL COMMENT 'e.g. 2026-Q1',
  `assessment_date` date NOT NULL,
  `status` enum('draft','submitted','reviewed','approved','rejected') DEFAULT 'draft',
  `overall_self_rating` int(11) DEFAULT NULL COMMENT '1-5 overall self performance rating',
  `career_goals` text DEFAULT NULL,
  `strengths_noted` text DEFAULT NULL,
  `improvement_areas` text DEFAULT NULL,
  `training_requests` text DEFAULT NULL COMMENT 'Trainings employee wants to attend',
  `reviewed_by` int(11) DEFAULT NULL COMMENT 'Supervisor/HR who reviewed',
  `reviewer_notes` text DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Employee self-assessments submitted via ESS dashboard (Step 3)';

-- --------------------------------------------------------

--
-- Table structure for table `self_assessment_competencies`
--

CREATE TABLE `self_assessment_competencies` (
  `id` int(11) NOT NULL,
  `self_assessment_id` int(11) NOT NULL,
  `competency_id` int(11) NOT NULL,
  `self_rated_level` enum('not_assessed','beginner','intermediate','advanced') DEFAULT 'not_assessed',
  `confidence_score` int(11) DEFAULT NULL COMMENT '1-5: How confident are you in this skill?',
  `evidence_notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Individual competency ratings within a self-assessment';

-- --------------------------------------------------------

--
-- Table structure for table `shifts`
--

CREATE TABLE `shifts` (
  `id` int(11) NOT NULL,
  `shift_name` varchar(100) NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `break_minutes` int(11) DEFAULT 60,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `name` varchar(100) GENERATED ALWAYS AS (`shift_name`) STORED COMMENT 'hr3 alias for shift_name',
  `break_duration_minutes` int(11) GENERATED ALWAYS AS (`break_minutes`) STORED COMMENT 'hr3 alias for break_minutes',
  `grace_period_minutes` int(11) DEFAULT 5,
  `regular_hours` decimal(4,2) DEFAULT 8.00,
  `shift_type` enum('fixed','rotating','flexible') DEFAULT 'fixed',
  `is_overnight` tinyint(1) DEFAULT 0,
  `is_active` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `shifts`
--

INSERT INTO `shifts` (`id`, `shift_name`, `start_time`, `end_time`, `break_minutes`, `created_at`, `grace_period_minutes`, `regular_hours`, `shift_type`, `is_overnight`, `is_active`) VALUES
(1, 'Morning Shift', '06:00:00', '14:00:00', 60, '2026-03-17 05:46:49', 5, 8.00, 'fixed', 0, 1),
(2, 'Afternoon Shift', '14:00:00', '22:00:00', 60, '2026-03-17 05:46:49', 5, 8.00, 'fixed', 0, 1),
(3, 'Night Shift', '22:00:00', '06:00:00', 60, '2026-03-17 05:46:49', 5, 8.00, 'fixed', 0, 1),
(4, 'Day Shift', '08:00:00', '17:00:00', 60, '2026-03-17 05:46:49', 5, 8.00, 'fixed', 0, 1);

-- --------------------------------------------------------

--
-- Table structure for table `shift_swap_requests`
--

CREATE TABLE `shift_swap_requests` (
  `id` int(11) NOT NULL,
  `request_no` varchar(20) NOT NULL,
  `requester_id` int(11) NOT NULL,
  `target_employee_id` int(11) NOT NULL,
  `schedule_id` int(11) NOT NULL,
  `swap_date` date NOT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `succession_candidates`
--

CREATE TABLE `succession_candidates` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `target_position_id` int(11) NOT NULL,
  `succession_plan_id` int(11) DEFAULT NULL,
  `evaluation_date` date NOT NULL,
  `evaluated_by` int(11) DEFAULT NULL,
  `total_requirements` int(11) DEFAULT 0,
  `requirements_met` int(11) DEFAULT 0,
  `requirements_unmet` int(11) DEFAULT 0,
  `readiness_pct` decimal(5,2) DEFAULT 0.00 COMMENT 'requirements_met / total * 100',
  `competency_score` decimal(5,2) DEFAULT 0.00,
  `training_score` decimal(5,2) DEFAULT 0.00,
  `overall_score` decimal(5,2) DEFAULT 0.00,
  `promotion_status` enum('ready_for_promotion','needs_development','not_eligible') DEFAULT 'needs_development',
  `status` enum('active','promoted','removed','on_hold') DEFAULT 'active',
  `evaluator_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `avg_competency_score` decimal(4,2) DEFAULT 0.00,
  `high_potential` tinyint(1) DEFAULT 0,
  `flagged_by` int(11) DEFAULT NULL,
  `flagged_at` datetime DEFAULT NULL,
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Formal succession candidate records per target position (Step 5)';

-- --------------------------------------------------------

--
-- Table structure for table `succession_candidate_gaps`
--

CREATE TABLE `succession_candidate_gaps` (
  `id` int(11) NOT NULL,
  `candidate_id` int(11) NOT NULL,
  `requirement_id` int(11) NOT NULL,
  `gap_type` enum('competency','certification','training','experience_years','performance_score') NOT NULL,
  `gap_description` varchar(255) DEFAULT NULL,
  `required_value` varchar(100) DEFAULT NULL,
  `current_value` varchar(100) DEFAULT NULL,
  `is_resolved` tinyint(1) DEFAULT 0,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Unmet requirements per succession candidate (Step 5)';

-- --------------------------------------------------------

--
-- Table structure for table `succession_development_actions`
--

CREATE TABLE `succession_development_actions` (
  `id` int(11) NOT NULL,
  `pool_id` int(11) NOT NULL,
  `assigned_to` int(11) DEFAULT NULL COMMENT 'employee_id responsible',
  `assigned_by` int(11) DEFAULT NULL,
  `training_id` int(11) DEFAULT NULL COMMENT 'Links to training_programs if action_type=training',
  `program_id` int(11) DEFAULT NULL COMMENT 'Links to learning_programs if action_type=learning',
  `competency_id` int(11) DEFAULT NULL COMMENT 'Target competency for this action',
  `priority` enum('low','medium','high','critical') DEFAULT 'medium',
  `action_type` enum('training','learning','mentoring','stretch_assignment','coaching') NOT NULL,
  `description` text NOT NULL,
  `target_date` date DEFAULT NULL,
  `status` enum('pending','in_progress','completed') DEFAULT 'pending',
  `completed_at` timestamp NULL DEFAULT NULL,
  `outcome_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `succession_development_plan`
--

CREATE TABLE `succession_development_plan` (
  `id` int(11) NOT NULL,
  `candidate_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `target_position_id` int(11) NOT NULL,
  `plan_title` varchar(200) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `target_completion_date` date DEFAULT NULL,
  `status` enum('draft','active','completed','cancelled') DEFAULT 'draft',
  `completion_pct` int(11) DEFAULT 0,
  `last_reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Development plans for succession candidates needing development (Step 6)';

-- --------------------------------------------------------

--
-- Table structure for table `succession_plans`
--

CREATE TABLE `succession_plans` (
  `id` int(11) NOT NULL,
  `target_position_id` int(11) NOT NULL,
  `description` text DEFAULT NULL,
  `review_date` date DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `status` enum('active','under_review','finalized') DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `succession_plans`
--

INSERT INTO `succession_plans` (`id`, `target_position_id`, `description`, `review_date`, `created_by`, `status`, `created_at`, `updated_at`) VALUES
(1, 1, NULL, NULL, 1, 'active', '2026-03-15 06:35:32', '2026-03-17 05:20:47'),
(2, 6, NULL, NULL, 1, 'active', '2026-03-15 06:35:32', '2026-03-17 05:20:47'),
(3, 5, NULL, NULL, 1, 'under_review', '2026-03-15 06:35:32', '2026-03-17 05:20:47'),
(0, 6, NULL, NULL, 1, 'active', '2026-03-17 16:41:08', '2026-03-17 16:41:08');

-- --------------------------------------------------------

--
-- Table structure for table `succession_pool`
--

CREATE TABLE `succession_pool` (
  `id` int(11) NOT NULL,
  `plan_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `readiness_level` enum('ready_now','ready_1_2_years','ready_3_plus_years') DEFAULT 'ready_3_plus_years',
  `performance_score` decimal(5,2) DEFAULT 0.00,
  `competency_score` decimal(5,2) DEFAULT 0.00,
  `overall_score` decimal(5,2) DEFAULT 0.00,
  `development_plan` text DEFAULT NULL,
  `priority_rank` int(11) DEFAULT 0,
  `status` enum('active','promoted','inactive') DEFAULT 'active',
  `notes` text DEFAULT NULL,
  `added_by` int(11) DEFAULT NULL,
  `added_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `last_reviewed_at` timestamp NULL DEFAULT NULL,
  `readiness_score` decimal(5,2) DEFAULT 0.00 COMMENT 'Auto-calculated: avg of competency_score + performance_score',
  `promotion_readiness` enum('ready_for_promotion','needs_development','not_eligible') DEFAULT 'needs_development',
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `succession_pool`
--

INSERT INTO `succession_pool` (`id`, `plan_id`, `employee_id`, `readiness_level`, `performance_score`, `competency_score`, `overall_score`, `development_plan`, `priority_rank`, `status`, `notes`, `added_by`, `added_at`, `last_reviewed_at`, `readiness_score`, `promotion_readiness`, `reviewed_at`, `updated_at`) VALUES
(0, 0, 14, 'ready_now', 0.00, 33.30, 16.70, '', 0, 'active', NULL, NULL, '2026-03-17 16:41:18', NULL, 0.00, 'needs_development', NULL, '2026-03-17 16:41:18');

-- --------------------------------------------------------

--
-- Table structure for table `timesheets`
--

CREATE TABLE `timesheets` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `work_date` date NOT NULL,
  `work_hours` decimal(6,4) DEFAULT 0.0000,
  `ot_hours` decimal(6,4) DEFAULT 0.0000,
  `late_minutes` int(11) DEFAULT 0,
  `undertime_mins` int(11) DEFAULT 0,
  `status` enum('draft','pending','approved','rejected','locked') DEFAULT 'draft',
  `submitted_at` datetime DEFAULT NULL,
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `rejection_note` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp(),
  `leave_status` varchar(50) DEFAULT NULL,
  `is_flagged` tinyint(1) DEFAULT 0,
  `flag_reason` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `timesheets`
--

INSERT INTO `timesheets` (`id`, `employee_id`, `period_start`, `period_end`, `work_date`, `work_hours`, `ot_hours`, `late_minutes`, `undertime_mins`, `status`, `submitted_at`, `approved_by`, `approved_at`, `rejection_note`, `created_at`, `updated_at`, `leave_status`, `is_flagged`, `flag_reason`) VALUES
(1, 14, '0000-00-00', '0000-00-00', '2026-03-19', 0.1028, 0.0000, 0, 0, 'pending', NULL, NULL, NULL, NULL, '2026-03-19 19:11:24', '2026-03-19 19:11:24', NULL, 0, NULL),
(2, 18, '0000-00-00', '0000-00-00', '2026-03-20', 0.0031, 0.0000, 0, 0, 'pending', NULL, NULL, NULL, NULL, '2026-03-20 06:19:49', '2026-03-20 06:19:49', NULL, 0, NULL),
(3, 18, '2026-03-01', '2026-03-31', '2026-03-26', 8.0000, 0.0000, 0, 0, 'draft', NULL, NULL, NULL, NULL, '2026-03-20 13:38:21', '2026-03-20 13:38:21', NULL, 0, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `timesheet_approvals`
--

CREATE TABLE `timesheet_approvals` (
  `id` int(11) NOT NULL,
  `timesheet_id` int(11) NOT NULL,
  `approver_id` int(11) NOT NULL,
  `action` enum('approved','rejected') NOT NULL,
  `note` text DEFAULT NULL,
  `acted_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `timesheet_corrections`
--

CREATE TABLE `timesheet_corrections` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `timesheet_id` int(11) DEFAULT NULL,
  `correction_date` date NOT NULL,
  `issue_type` enum('missing_clock_in','missing_clock_out','wrong_hours','other') DEFAULT 'other',
  `reason` text NOT NULL,
  `requested_in` time DEFAULT NULL,
  `requested_out` time DEFAULT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `review_note` text DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `trainings`
--

CREATE TABLE `trainings` (
  `id` int(11) NOT NULL,
  `training_code` varchar(30) NOT NULL,
  `title` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `category` varchar(100) DEFAULT NULL,
  `trainer` varchar(150) DEFAULT NULL,
  `duration_hours` decimal(5,1) DEFAULT 0.0,
  `schedule_date` date DEFAULT NULL,
  `location` varchar(150) DEFAULT NULL,
  `status` enum('upcoming','ongoing','completed','cancelled') DEFAULT 'upcoming',
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `training_assessment_results`
--

CREATE TABLE `training_assessment_results` (
  `id` int(11) NOT NULL,
  `assignment_id` int(11) DEFAULT NULL COMMENT 'Links to training_assignments',
  `nomination_id` int(11) DEFAULT NULL COMMENT 'Links to training_nominations (if from nominations flow)',
  `employee_id` int(11) NOT NULL,
  `training_id` int(11) DEFAULT NULL,
  `program_id` int(11) DEFAULT NULL,
  `competency_id` int(11) DEFAULT NULL,
  `pre_training_level` enum('not_assessed','beginner','intermediate','advanced') DEFAULT 'not_assessed',
  `post_training_level` enum('not_assessed','beginner','intermediate','advanced') DEFAULT 'not_assessed',
  `score` decimal(5,2) DEFAULT 0.00,
  `passing_score` int(11) DEFAULT 75,
  `passed` tinyint(1) DEFAULT 0,
  `assessment_date` date DEFAULT NULL,
  `assessed_by` int(11) DEFAULT NULL,
  `feedback` text DEFAULT NULL,
  `competency_updated` tinyint(1) DEFAULT 0 COMMENT '1 = employee_competencies already updated (Step 7)',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Post-training assessment scores and results (Step 6)';

-- --------------------------------------------------------

--
-- Table structure for table `training_effectiveness`
--

CREATE TABLE `training_effectiveness` (
  `id` int(11) NOT NULL,
  `training_id` int(11) DEFAULT NULL,
  `program_id` int(11) DEFAULT NULL,
  `evaluation_period` varchar(20) DEFAULT NULL COMMENT 'e.g. 2026-Q1',
  `total_participants` int(11) DEFAULT 0,
  `pass_count` int(11) DEFAULT 0,
  `fail_count` int(11) DEFAULT 0,
  `pass_rate` decimal(5,2) DEFAULT 0.00 COMMENT 'Percentage',
  `avg_score` decimal(5,2) DEFAULT 0.00,
  `avg_content_rating` decimal(3,2) DEFAULT 0.00,
  `avg_trainer_rating` decimal(3,2) DEFAULT 0.00,
  `avg_overall_rating` decimal(3,2) DEFAULT 0.00,
  `recommend_rate` decimal(5,2) DEFAULT 0.00 COMMENT '% who would recommend',
  `competency_improvement_rate` decimal(5,2) DEFAULT 0.00 COMMENT '% of participants whose competency level improved',
  `effectiveness_score` decimal(5,2) DEFAULT 0.00 COMMENT 'Composite effectiveness score 0-100',
  `effectiveness_label` enum('poor','fair','good','excellent') DEFAULT 'fair',
  `calculated_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Aggregated training effectiveness metrics (Step 2)';

-- --------------------------------------------------------

--
-- Table structure for table `training_evaluations`
--

CREATE TABLE `training_evaluations` (
  `id` int(11) NOT NULL,
  `training_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `content_rating` int(11) DEFAULT NULL,
  `trainer_rating` int(11) DEFAULT NULL,
  `venue_rating` int(11) DEFAULT NULL,
  `overall_rating` int(11) DEFAULT NULL,
  `knowledge_gained_rating` int(11) DEFAULT NULL COMMENT '1-5: Did training improve knowledge?',
  `would_recommend` tinyint(1) DEFAULT NULL COMMENT '1=Yes, 0=No',
  `training_effectiveness_score` decimal(5,2) DEFAULT NULL COMMENT 'Auto-calculated from all ratings',
  `feedback` text DEFAULT NULL,
  `improvement_suggestions` text DEFAULT NULL,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `training_nominations`
--

CREATE TABLE `training_nominations` (
  `id` int(11) NOT NULL,
  `training_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `nominated_by` int(11) DEFAULT NULL,
  `nomination_type` enum('competency_gap','manager_recommendation','self_request') DEFAULT 'manager_recommendation',
  `gap_id` int(11) DEFAULT NULL COMMENT 'Source gap if auto-assigned',
  `due_date` date DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `certificate_no` varchar(100) DEFAULT NULL,
  `status` enum('pending','confirmed','declined','attended','absent','passed','failed') DEFAULT 'pending',
  `confirmed_at` timestamp NULL DEFAULT NULL,
  `score` int(11) DEFAULT 0,
  `feedback` text DEFAULT NULL,
  `certificate_issued` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `training_nominations`
--

INSERT INTO `training_nominations` (`id`, `training_id`, `employee_id`, `nominated_by`, `nomination_type`, `gap_id`, `due_date`, `started_at`, `completed_at`, `certificate_no`, `status`, `confirmed_at`, `score`, `feedback`, `certificate_issued`, `created_at`, `updated_at`) VALUES
(1, 2, 4, 1, 'competency_gap', NULL, NULL, NULL, NULL, NULL, 'attended', NULL, 80, '', 0, '2026-03-17 05:22:06', '2026-03-17 05:23:02');

-- --------------------------------------------------------

--
-- Table structure for table `training_programs`
--

CREATE TABLE `training_programs` (
  `id` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `type` enum('in_house','external','online','on_the_job') DEFAULT 'in_house',
  `trainer_name` varchar(100) DEFAULT NULL,
  `trainer_id` int(11) DEFAULT NULL,
  `venue` varchar(200) DEFAULT NULL,
  `is_online` tinyint(1) DEFAULT 0,
  `online_link` varchar(500) DEFAULT NULL,
  `start_date` datetime DEFAULT NULL,
  `end_date` datetime DEFAULT NULL,
  `max_participants` int(11) DEFAULT 20,
  `status` enum('draft','open','ongoing','completed','cancelled') DEFAULT 'draft',
  `competency_id` int(11) DEFAULT NULL,
  `competency_level_target` enum('beginner','intermediate','advanced') DEFAULT 'intermediate',
  `duration_hours` decimal(5,2) DEFAULT 0.00,
  `prerequisite_training_id` int(11) DEFAULT NULL,
  `passing_score` int(11) DEFAULT 75,
  `has_certificate` tinyint(1) DEFAULT 0,
  `certificate_validity_months` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `training_programs`
--

INSERT INTO `training_programs` (`id`, `title`, `description`, `type`, `trainer_name`, `trainer_id`, `venue`, `is_online`, `online_link`, `start_date`, `end_date`, `max_participants`, `status`, `competency_id`, `competency_level_target`, `duration_hours`, `prerequisite_training_id`, `passing_score`, `has_certificate`, `certificate_validity_months`, `created_by`, `created_at`, `updated_at`) VALUES
(1, 'HACCP Certification Training', 'Official food safety certification', 'in_house', 'Chef Roberto Lim', NULL, 'Training Room A', 0, NULL, '2026-03-20 09:00:00', '2026-03-20 17:00:00', 15, 'open', 2, 'intermediate', 0.00, NULL, 75, 0, NULL, 1, '2026-03-15 06:35:32', '2026-03-17 04:59:15'),
(2, 'Supervisory Skills Workshop', 'Develop supervisory capabilities', 'in_house', 'HR Manager', NULL, 'Conference Room', 0, NULL, '2026-04-05 09:00:00', '2026-04-06 17:00:00', 20, 'open', 3, 'intermediate', 0.00, NULL, 75, 0, NULL, 1, '2026-03-15 06:35:32', '2026-03-17 04:59:15'),
(3, 'Guest Relations Masterclass', 'Advanced guest handling techniques', 'external', 'John Smith', NULL, 'Grand Ballroom', 0, NULL, '2026-03-28 08:00:00', '2026-03-28 17:00:00', 25, 'open', 5, 'intermediate', 0.00, NULL, 75, 0, NULL, 1, '2026-03-15 06:35:32', '2026-03-17 04:59:15');

-- --------------------------------------------------------

--
-- Table structure for table `training_records`
--

CREATE TABLE `training_records` (
  `id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `training_id` int(11) DEFAULT NULL COMMENT 'Links to training_programs',
  `program_id` int(11) DEFAULT NULL COMMENT 'Links to learning_programs',
  `nomination_id` int(11) DEFAULT NULL COMMENT 'Source nomination if applicable',
  `assignment_id` int(11) DEFAULT NULL COMMENT 'Source training_assignment if applicable',
  `completion_status` enum('completed','failed','incomplete','withdrawn') NOT NULL,
  `score` decimal(5,2) DEFAULT NULL,
  `passing_score` int(11) DEFAULT 75,
  `passed` tinyint(1) DEFAULT 0,
  `training_hours` decimal(5,2) DEFAULT 0.00,
  `start_date` date DEFAULT NULL,
  `completion_date` date DEFAULT NULL,
  `certification_status` enum('not_applicable','pending','issued','expired') DEFAULT 'not_applicable',
  `certificate_no` varchar(100) DEFAULT NULL,
  `certificate_issued_date` date DEFAULT NULL,
  `certificate_expiry_date` date DEFAULT NULL,
  `competency_id` int(11) DEFAULT NULL COMMENT 'Competency addressed by this training',
  `pre_training_level` enum('not_assessed','beginner','intermediate','advanced') DEFAULT 'not_assessed',
  `post_training_level` enum('not_assessed','beginner','intermediate','advanced') DEFAULT 'not_assessed',
  `recorded_by` int(11) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Official training completion records — source of truth (Step 1)';

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `username` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `role` enum('admin','hr_manager','supervisor','manager') DEFAULT 'hr_manager',
  `email` varchar(150) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `employee_id` int(11) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `username`, `password`, `full_name`, `role`, `email`, `created_at`, `employee_id`, `is_active`) VALUES
(1, 'admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'System Administrator', 'admin', 'admin@hotel.com', '2026-03-17 05:17:35', NULL, 1),
(2, 'hr_manager', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'HR Manager', 'hr_manager', 'hrmanager@hotel.com', '2026-03-17 05:17:35', NULL, 1),
(3, 'supervisor1', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Kitchen Supervisor', 'supervisor', 'kitchen.sup@hotel.com', '2026-03-17 05:17:35', NULL, 1);

-- --------------------------------------------------------

--
-- Stand-in structure for view `v_competency_gaps_summary`
-- (See below for the actual view)
--
CREATE TABLE `v_competency_gaps_summary` (
`employee_id` int(11)
,`employee_name` varchar(201)
,`employee_no` varchar(20)
,`department` varchar(100)
,`job_position` varchar(100)
,`competency` varchar(100)
,`competency_category` varchar(100)
,`required_level` enum('beginner','intermediate','advanced')
,`current_level` enum('beginner','intermediate','advanced','not_assessed')
,`gap_level` int(11)
,`priority` enum('low','medium','high','critical')
,`gap_status` enum('open','in_training','closed','re_assessed')
,`auto_assigned` tinyint(1)
,`analysis_date` date
,`resolved_at` timestamp
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `v_employee_competency_overview`
-- (See below for the actual view)
--
CREATE TABLE `v_employee_competency_overview` (
`employee_id` int(11)
,`employee_name` varchar(201)
,`employee_no` varchar(20)
,`job_position` varchar(100)
,`department` varchar(100)
,`competency` varchar(100)
,`category` varchar(100)
,`required_level` enum('beginner','intermediate','advanced')
,`current_level` varchar(12)
,`last_assessed` date
,`Name_exp_11` varchar(12)
);

-- --------------------------------------------------------

--
-- Structure for view `v_competency_gaps_summary`
--
DROP TABLE IF EXISTS `v_competency_gaps_summary`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_competency_gaps_summary`  AS SELECT `e`.`id` AS `employee_id`, concat(`e`.`first_name`,' ',`e`.`last_name`) AS `employee_name`, `e`.`employee_no` AS `employee_no`, `d`.`name` AS `department`, `jp`.`title` AS `job_position`, `c`.`name` AS `competency`, `cc`.`name` AS `competency_category`, `g`.`required_level` AS `required_level`, `g`.`current_level` AS `current_level`, `g`.`gap_level` AS `gap_level`, `g`.`priority` AS `priority`, `g`.`status` AS `gap_status`, `g`.`auto_assigned` AS `auto_assigned`, `g`.`analysis_date` AS `analysis_date`, `g`.`resolved_at` AS `resolved_at` FROM (((((`competency_gap_analysis` `g` join `employees` `e` on(`e`.`id` = `g`.`employee_id`)) join `competencies` `c` on(`c`.`id` = `g`.`competency_id`)) join `competency_categories` `cc` on(`cc`.`id` = `c`.`category_id`)) join `job_positions` `jp` on(`jp`.`id` = `e`.`job_position_id`)) join `departments` `d` on(`d`.`id` = `e`.`department_id`)) ;

-- --------------------------------------------------------

--
-- Structure for view `v_employee_competency_overview`
--
DROP TABLE IF EXISTS `v_employee_competency_overview`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_employee_competency_overview`  AS SELECT `e`.`id` AS `employee_id`, concat(`e`.`first_name`,' ',`e`.`last_name`) AS `employee_name`, `e`.`employee_no` AS `employee_no`, `jp`.`title` AS `job_position`, `d`.`name` AS `department`, `c`.`name` AS `competency`, `cc`.`name` AS `category`, `pc`.`required_level` AS `required_level`, coalesce(`ec`.`current_level`,'not_assessed') AS `current_level`, `ec`.`assessment_date` AS `last_assessed`, CASE WHEN `ec`.`current_level` is null OR `ec`.`current_level` = 'not_assessed' THEN 'Not Assessed' WHEN `ec`.`current_level` = `pc`.`required_level` THEN 'Met' END AS `Name_exp_11` FROM ((((((`employees` `e` join `job_positions` `jp` on(`jp`.`id` = `e`.`job_position_id`)) join `departments` `d` on(`d`.`id` = `e`.`department_id`)) join `position_competencies` `pc` on(`pc`.`job_position_id` = `jp`.`id`)) join `competencies` `c` on(`c`.`id` = `pc`.`competency_id`)) join `competency_categories` `cc` on(`cc`.`id` = `c`.`category_id`)) left join `employee_competencies` `ec` on(`ec`.`employee_id` = `e`.`id` and `ec`.`competency_id` = `c`.`id`)) WHERE `e`.`status` = 'active' ;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `announcements`
--
ALTER TABLE `announcements`
  ADD PRIMARY KEY (`id`),
  ADD KEY `department_id` (`department_id`),
  ADD KEY `posted_by` (`posted_by`);

--
-- Indexes for table `applicants`
--
ALTER TABLE `applicants`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `applicant_no` (`applicant_no`),
  ADD KEY `department_id` (`department_id`),
  ADD KEY `interviewer_id` (`interviewer_id`),
  ADD KEY `vacancy_id` (`vacancy_id`);

--
-- Indexes for table `applicant_documents`
--
ALTER TABLE `applicant_documents`
  ADD PRIMARY KEY (`document_id`),
  ADD KEY `applicant_id` (`applicant_id`);

--
-- Indexes for table `applicant_notes`
--
ALTER TABLE `applicant_notes`
  ADD PRIMARY KEY (`note_id`),
  ADD KEY `applicant_id` (`applicant_id`);

--
-- Indexes for table `attendance`
--
ALTER TABLE `attendance`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_emp_date` (`employee_id`,`attend_date`),
  ADD KEY `schedule_id` (`schedule_id`);

--
-- Indexes for table `attendance_exceptions`
--
ALTER TABLE `attendance_exceptions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `employee_id` (`employee_id`);

--
-- Indexes for table `attendance_logs`
--
ALTER TABLE `attendance_logs`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_emp_date` (`employee_id`,`log_date`);

--
-- Indexes for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `benefits`
--
ALTER TABLE `benefits`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `career_paths`
--
ALTER TABLE `career_paths`
  ADD PRIMARY KEY (`id`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `created_by` (`created_by`);

--
-- Indexes for table `claims`
--
ALTER TABLE `claims`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_claims_employee` (`employee_id`),
  ADD KEY `idx_claims_status` (`status`);

--
-- Indexes for table `claim_approvals`
--
ALTER TABLE `claim_approvals`
  ADD PRIMARY KEY (`id`),
  ADD KEY `claim_id` (`claim_id`);

--
-- Indexes for table `claim_attachments`
--
ALTER TABLE `claim_attachments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `claim_id` (`claim_id`);

--
-- Indexes for table `claim_types`
--
ALTER TABLE `claim_types`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `code` (`code`);

--
-- Indexes for table `compensation_plans`
--
ALTER TABLE `compensation_plans`
  ADD PRIMARY KEY (`id`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `approved_by` (`approved_by`);

--
-- Indexes for table `competency_training_recommendations`
--
ALTER TABLE `competency_training_recommendations`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `departments`
--
ALTER TABLE `departments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `dept_code` (`dept_code`);

--
-- Indexes for table `employees`
--
ALTER TABLE `employees`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `employee_no` (`employee_no`),
  ADD KEY `applicant_id` (`applicant_id`),
  ADD KEY `department_id` (`department_id`);

--
-- Indexes for table `employee_accounts`
--
ALTER TABLE `employee_accounts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `employee_id` (`employee_id`),
  ADD UNIQUE KEY `username` (`username`),
  ADD UNIQUE KEY `qr_token` (`qr_token`);

--
-- Indexes for table `employee_benefits`
--
ALTER TABLE `employee_benefits`
  ADD PRIMARY KEY (`id`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `benefit_id` (`benefit_id`);

--
-- Indexes for table `employee_documents`
--
ALTER TABLE `employee_documents`
  ADD PRIMARY KEY (`id`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `verified_by` (`verified_by`);

--
-- Indexes for table `employee_schedules`
--
ALTER TABLE `employee_schedules`
  ADD PRIMARY KEY (`id`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `shift_id` (`shift_id`),
  ADD KEY `created_by` (`created_by`);

--
-- Indexes for table `evaluation_criteria`
--
ALTER TABLE `evaluation_criteria`
  ADD PRIMARY KEY (`criteria_id`);

--
-- Indexes for table `hr1_training_assignments`
--
ALTER TABLE `hr1_training_assignments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `training_id` (`training_id`),
  ADD KEY `employee_id` (`employee_id`);

--
-- Indexes for table `hr2_admins`
--
ALTER TABLE `hr2_admins`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`),
  ADD UNIQUE KEY `email` (`email`);

--
-- Indexes for table `hr_request_types`
--
ALTER TABLE `hr_request_types`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `hr_tickets`
--
ALTER TABLE `hr_tickets`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `ticket_no` (`ticket_no`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `request_type_id` (`request_type_id`),
  ADD KEY `assigned_to` (`assigned_to`);

--
-- Indexes for table `interview_evaluations`
--
ALTER TABLE `interview_evaluations`
  ADD PRIMARY KEY (`evaluation_id`),
  ADD KEY `candidate_id` (`candidate_id`);

--
-- Indexes for table `interview_schedule`
--
ALTER TABLE `interview_schedule`
  ADD PRIMARY KEY (`interview_id`),
  ADD KEY `candidate_id` (`candidate_id`);

--
-- Indexes for table `jobs`
--
ALTER TABLE `jobs`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `job_no` (`job_no`),
  ADD KEY `posted_by` (`posted_by`);

--
-- Indexes for table `job_applications`
--
ALTER TABLE `job_applications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `job_id` (`job_id`);

--
-- Indexes for table `job_vacancies`
--
ALTER TABLE `job_vacancies`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `vacancy_no` (`vacancy_no`),
  ADD KEY `department_id` (`department_id`),
  ADD KEY `requested_by` (`requested_by`),
  ADD KEY `approved_by` (`approved_by`);

--
-- Indexes for table `learning_assignments`
--
ALTER TABLE `learning_assignments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_assign` (`material_id`,`employee_id`);

--
-- Indexes for table `learning_competency_links`
--
ALTER TABLE `learning_competency_links`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_lc` (`material_id`,`competency_id`);

--
-- Indexes for table `learning_notifications`
--
ALTER TABLE `learning_notifications`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `learning_progress`
--
ALTER TABLE `learning_progress`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_prog` (`material_id`,`employee_id`);

--
-- Indexes for table `leave_balances`
--
ALTER TABLE `leave_balances`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_emp_leave_year` (`employee_id`,`leave_type_id`,`year`),
  ADD KEY `leave_type_id` (`leave_type_id`);

--
-- Indexes for table `leave_policies`
--
ALTER TABLE `leave_policies`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `leave_type_id` (`leave_type_id`);

--
-- Indexes for table `leave_requests`
--
ALTER TABLE `leave_requests`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `request_no` (`request_no`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `leave_type_id` (`leave_type_id`),
  ADD KEY `reviewed_by` (`reviewed_by`);

--
-- Indexes for table `leave_types`
--
ALTER TABLE `leave_types`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `manager_feedback`
--
ALTER TABLE `manager_feedback`
  ADD PRIMARY KEY (`feedback_id`),
  ADD KEY `evaluation_id` (`evaluation_id`);

--
-- Indexes for table `onboarding_records`
--
ALTER TABLE `onboarding_records`
  ADD PRIMARY KEY (`id`),
  ADD KEY `employee_id` (`employee_id`);

--
-- Indexes for table `onboarding_tasks`
--
ALTER TABLE `onboarding_tasks`
  ADD PRIMARY KEY (`id`),
  ADD KEY `employee_id` (`employee_id`);

--
-- Indexes for table `payroll`
--
ALTER TABLE `payroll`
  ADD PRIMARY KEY (`id`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `processed_by` (`processed_by`);

--
-- Indexes for table `payroll_data`
--
ALTER TABLE `payroll_data`
  ADD PRIMARY KEY (`id`),
  ADD KEY `payroll_period_id` (`payroll_period_id`),
  ADD KEY `employee_id` (`employee_id`);

--
-- Indexes for table `payroll_periods`
--
ALTER TABLE `payroll_periods`
  ADD PRIMARY KEY (`id`),
  ADD KEY `created_by` (`created_by`);

--
-- Indexes for table `payroll_records`
--
ALTER TABLE `payroll_records`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `payslips`
--
ALTER TABLE `payslips`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `payslip_no` (`payslip_no`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `period_id` (`period_id`);

--
-- Indexes for table `performance_decisions`
--
ALTER TABLE `performance_decisions`
  ADD PRIMARY KEY (`decision_id`),
  ADD KEY `evaluation_id` (`evaluation_id`);

--
-- Indexes for table `performance_evaluations`
--
ALTER TABLE `performance_evaluations`
  ADD PRIMARY KEY (`evaluation_id`),
  ADD KEY `employee_id` (`employee_id`);

--
-- Indexes for table `performance_reviews`
--
ALTER TABLE `performance_reviews`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `review_no` (`review_no`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `reviewer_id` (`reviewer_id`);

--
-- Indexes for table `positions`
--
ALTER TABLE `positions`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `qr_codes`
--
ALTER TABLE `qr_codes`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `employee_id` (`employee_id`),
  ADD UNIQUE KEY `qr_data` (`qr_data`);

--
-- Indexes for table `qr_tokens`
--
ALTER TABLE `qr_tokens`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `token` (`token`),
  ADD KEY `employee_id` (`employee_id`);

--
-- Indexes for table `recognition_nominations`
--
ALTER TABLE `recognition_nominations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `nomination_no` (`nomination_no`),
  ADD KEY `employee_id` (`employee_id`),
  ADD KEY `nominated_by` (`nominated_by`),
  ADD KEY `reviewed_by` (`reviewed_by`);

--
-- Indexes for table `recruitment_candidates`
--
ALTER TABLE `recruitment_candidates`
  ADD PRIMARY KEY (`candidate_id`),
  ADD UNIQUE KEY `uq_applicant` (`applicant_id`);

--
-- Indexes for table `recruitment_notes`
--
ALTER TABLE `recruitment_notes`
  ADD PRIMARY KEY (`note_id`),
  ADD KEY `candidate_id` (`candidate_id`);

--
-- Indexes for table `recruitment_pipeline`
--
ALTER TABLE `recruitment_pipeline`
  ADD PRIMARY KEY (`id`),
  ADD KEY `vacancy_id` (`vacancy_id`),
  ADD KEY `applicant_id` (`applicant_id`);

--
-- Indexes for table `recruitment_status_history`
--
ALTER TABLE `recruitment_status_history`
  ADD PRIMARY KEY (`history_id`),
  ADD KEY `candidate_id` (`candidate_id`);

--
-- Indexes for table `schedules`
--
ALTER TABLE `schedules`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_emp_date` (`employee_id`,`work_date`),
  ADD KEY `shift_id` (`shift_id`);

--
-- Indexes for table `schedule_requests`
--
ALTER TABLE `schedule_requests`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `shifts`
--
ALTER TABLE `shifts`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `shift_swap_requests`
--
ALTER TABLE `shift_swap_requests`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `request_no` (`request_no`),
  ADD KEY `requester_id` (`requester_id`),
  ADD KEY `target_employee_id` (`target_employee_id`),
  ADD KEY `schedule_id` (`schedule_id`),
  ADD KEY `reviewed_by` (`reviewed_by`);

--
-- Indexes for table `timesheets`
--
ALTER TABLE `timesheets`
  ADD PRIMARY KEY (`id`),
  ADD KEY `employee_id` (`employee_id`);

--
-- Indexes for table `timesheet_approvals`
--
ALTER TABLE `timesheet_approvals`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `timesheet_corrections`
--
ALTER TABLE `timesheet_corrections`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `trainings`
--
ALTER TABLE `trainings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `training_code` (`training_code`),
  ADD KEY `created_by` (`created_by`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `announcements`
--
ALTER TABLE `announcements`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `applicants`
--
ALTER TABLE `applicants`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `applicant_documents`
--
ALTER TABLE `applicant_documents`
  MODIFY `document_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `applicant_notes`
--
ALTER TABLE `applicant_notes`
  MODIFY `note_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `attendance`
--
ALTER TABLE `attendance`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=18;

--
-- AUTO_INCREMENT for table `attendance_exceptions`
--
ALTER TABLE `attendance_exceptions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `attendance_logs`
--
ALTER TABLE `attendance_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT for table `audit_logs`
--
ALTER TABLE `audit_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `benefits`
--
ALTER TABLE `benefits`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT for table `career_paths`
--
ALTER TABLE `career_paths`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `claims`
--
ALTER TABLE `claims`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT for table `claim_approvals`
--
ALTER TABLE `claim_approvals`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `claim_attachments`
--
ALTER TABLE `claim_attachments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT for table `claim_types`
--
ALTER TABLE `claim_types`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=17;

--
-- AUTO_INCREMENT for table `compensation_plans`
--
ALTER TABLE `compensation_plans`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `competency_training_recommendations`
--
ALTER TABLE `competency_training_recommendations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `departments`
--
ALTER TABLE `departments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `employees`
--
ALTER TABLE `employees`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=19;

--
-- AUTO_INCREMENT for table `employee_accounts`
--
ALTER TABLE `employee_accounts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `employee_benefits`
--
ALTER TABLE `employee_benefits`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `employee_documents`
--
ALTER TABLE `employee_documents`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `employee_schedules`
--
ALTER TABLE `employee_schedules`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `evaluation_criteria`
--
ALTER TABLE `evaluation_criteria`
  MODIFY `criteria_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `hr1_training_assignments`
--
ALTER TABLE `hr1_training_assignments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `hr2_admins`
--
ALTER TABLE `hr2_admins`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `hr_request_types`
--
ALTER TABLE `hr_request_types`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `hr_tickets`
--
ALTER TABLE `hr_tickets`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `interview_evaluations`
--
ALTER TABLE `interview_evaluations`
  MODIFY `evaluation_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `interview_schedule`
--
ALTER TABLE `interview_schedule`
  MODIFY `interview_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `jobs`
--
ALTER TABLE `jobs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `job_applications`
--
ALTER TABLE `job_applications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `job_vacancies`
--
ALTER TABLE `job_vacancies`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `learning_assignments`
--
ALTER TABLE `learning_assignments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=48;

--
-- AUTO_INCREMENT for table `learning_competency_links`
--
ALTER TABLE `learning_competency_links`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `learning_notifications`
--
ALTER TABLE `learning_notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=18;

--
-- AUTO_INCREMENT for table `learning_progress`
--
ALTER TABLE `learning_progress`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=49;

--
-- AUTO_INCREMENT for table `leave_balances`
--
ALTER TABLE `leave_balances`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `leave_policies`
--
ALTER TABLE `leave_policies`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `leave_requests`
--
ALTER TABLE `leave_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `leave_types`
--
ALTER TABLE `leave_types`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=15;

--
-- AUTO_INCREMENT for table `manager_feedback`
--
ALTER TABLE `manager_feedback`
  MODIFY `feedback_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `onboarding_records`
--
ALTER TABLE `onboarding_records`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `onboarding_tasks`
--
ALTER TABLE `onboarding_tasks`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=29;

--
-- AUTO_INCREMENT for table `payroll`
--
ALTER TABLE `payroll`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `payroll_data`
--
ALTER TABLE `payroll_data`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `payroll_periods`
--
ALTER TABLE `payroll_periods`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `payroll_records`
--
ALTER TABLE `payroll_records`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `payslips`
--
ALTER TABLE `payslips`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `performance_decisions`
--
ALTER TABLE `performance_decisions`
  MODIFY `decision_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `performance_evaluations`
--
ALTER TABLE `performance_evaluations`
  MODIFY `evaluation_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `performance_reviews`
--
ALTER TABLE `performance_reviews`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `positions`
--
ALTER TABLE `positions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `qr_codes`
--
ALTER TABLE `qr_codes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `qr_tokens`
--
ALTER TABLE `qr_tokens`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `recognition_nominations`
--
ALTER TABLE `recognition_nominations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `recruitment_candidates`
--
ALTER TABLE `recruitment_candidates`
  MODIFY `candidate_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `recruitment_notes`
--
ALTER TABLE `recruitment_notes`
  MODIFY `note_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `recruitment_pipeline`
--
ALTER TABLE `recruitment_pipeline`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `recruitment_status_history`
--
ALTER TABLE `recruitment_status_history`
  MODIFY `history_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `schedules`
--
ALTER TABLE `schedules`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `schedule_requests`
--
ALTER TABLE `schedule_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `shifts`
--
ALTER TABLE `shifts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `shift_swap_requests`
--
ALTER TABLE `shift_swap_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `timesheets`
--
ALTER TABLE `timesheets`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `timesheet_approvals`
--
ALTER TABLE `timesheet_approvals`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `timesheet_corrections`
--
ALTER TABLE `timesheet_corrections`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `trainings`
--
ALTER TABLE `trainings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `announcements`
--
ALTER TABLE `announcements`
  ADD CONSTRAINT `announcements_ibfk_1` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `announcements_ibfk_2` FOREIGN KEY (`posted_by`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `applicants`
--
ALTER TABLE `applicants`
  ADD CONSTRAINT `applicants_ibfk_1` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `applicants_ibfk_2` FOREIGN KEY (`interviewer_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `applicants_ibfk_3` FOREIGN KEY (`vacancy_id`) REFERENCES `job_vacancies` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `applicant_documents`
--
ALTER TABLE `applicant_documents`
  ADD CONSTRAINT `applicant_documents_ibfk_1` FOREIGN KEY (`applicant_id`) REFERENCES `applicants` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `applicant_notes`
--
ALTER TABLE `applicant_notes`
  ADD CONSTRAINT `applicant_notes_ibfk_1` FOREIGN KEY (`applicant_id`) REFERENCES `applicants` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `attendance`
--
ALTER TABLE `attendance`
  ADD CONSTRAINT `attendance_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `attendance_ibfk_2` FOREIGN KEY (`schedule_id`) REFERENCES `schedules` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `attendance_exceptions`
--
ALTER TABLE `attendance_exceptions`
  ADD CONSTRAINT `attendance_exceptions_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `attendance_logs`
--
ALTER TABLE `attendance_logs`
  ADD CONSTRAINT `attendance_logs_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `career_paths`
--
ALTER TABLE `career_paths`
  ADD CONSTRAINT `career_paths_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `career_paths_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `claim_approvals`
--
ALTER TABLE `claim_approvals`
  ADD CONSTRAINT `claim_approvals_ibfk_1` FOREIGN KEY (`claim_id`) REFERENCES `claims` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `claim_attachments`
--
ALTER TABLE `claim_attachments`
  ADD CONSTRAINT `claim_attachments_ibfk_1` FOREIGN KEY (`claim_id`) REFERENCES `claims` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `compensation_plans`
--
ALTER TABLE `compensation_plans`
  ADD CONSTRAINT `compensation_plans_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`),
  ADD CONSTRAINT `compensation_plans_ibfk_2` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `employees`
--
ALTER TABLE `employees`
  ADD CONSTRAINT `employees_ibfk_1` FOREIGN KEY (`applicant_id`) REFERENCES `applicants` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `employees_ibfk_2` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `employee_accounts`
--
ALTER TABLE `employee_accounts`
  ADD CONSTRAINT `employee_accounts_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `employee_benefits`
--
ALTER TABLE `employee_benefits`
  ADD CONSTRAINT `employee_benefits_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`),
  ADD CONSTRAINT `employee_benefits_ibfk_2` FOREIGN KEY (`benefit_id`) REFERENCES `benefits` (`id`);

--
-- Constraints for table `employee_documents`
--
ALTER TABLE `employee_documents`
  ADD CONSTRAINT `employee_documents_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `employee_documents_ibfk_2` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `employee_schedules`
--
ALTER TABLE `employee_schedules`
  ADD CONSTRAINT `employee_schedules_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `employee_schedules_ibfk_2` FOREIGN KEY (`shift_id`) REFERENCES `shifts` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `employee_schedules_ibfk_3` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `hr1_training_assignments`
--
ALTER TABLE `hr1_training_assignments`
  ADD CONSTRAINT `training_assignments_ibfk_1` FOREIGN KEY (`training_id`) REFERENCES `trainings` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `training_assignments_ibfk_2` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `hr_tickets`
--
ALTER TABLE `hr_tickets`
  ADD CONSTRAINT `hr_tickets_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `hr_tickets_ibfk_2` FOREIGN KEY (`request_type_id`) REFERENCES `hr_request_types` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `hr_tickets_ibfk_3` FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `interview_evaluations`
--
ALTER TABLE `interview_evaluations`
  ADD CONSTRAINT `interview_evaluations_ibfk_1` FOREIGN KEY (`candidate_id`) REFERENCES `recruitment_candidates` (`candidate_id`) ON DELETE CASCADE;

--
-- Constraints for table `interview_schedule`
--
ALTER TABLE `interview_schedule`
  ADD CONSTRAINT `interview_schedule_ibfk_1` FOREIGN KEY (`candidate_id`) REFERENCES `recruitment_candidates` (`candidate_id`) ON DELETE CASCADE;

--
-- Constraints for table `jobs`
--
ALTER TABLE `jobs`
  ADD CONSTRAINT `jobs_ibfk_1` FOREIGN KEY (`posted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `job_applications`
--
ALTER TABLE `job_applications`
  ADD CONSTRAINT `job_applications_ibfk_1` FOREIGN KEY (`job_id`) REFERENCES `jobs` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `job_vacancies`
--
ALTER TABLE `job_vacancies`
  ADD CONSTRAINT `job_vacancies_ibfk_1` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `job_vacancies_ibfk_2` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `job_vacancies_ibfk_3` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `leave_balances`
--
ALTER TABLE `leave_balances`
  ADD CONSTRAINT `leave_balances_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `leave_balances_ibfk_2` FOREIGN KEY (`leave_type_id`) REFERENCES `leave_types` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `leave_requests`
--
ALTER TABLE `leave_requests`
  ADD CONSTRAINT `leave_requests_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `leave_requests_ibfk_2` FOREIGN KEY (`leave_type_id`) REFERENCES `leave_types` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `leave_requests_ibfk_3` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `manager_feedback`
--
ALTER TABLE `manager_feedback`
  ADD CONSTRAINT `manager_feedback_ibfk_1` FOREIGN KEY (`evaluation_id`) REFERENCES `performance_evaluations` (`evaluation_id`) ON DELETE CASCADE;

--
-- Constraints for table `onboarding_records`
--
ALTER TABLE `onboarding_records`
  ADD CONSTRAINT `onboarding_records_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `onboarding_tasks`
--
ALTER TABLE `onboarding_tasks`
  ADD CONSTRAINT `onboarding_tasks_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `payroll`
--
ALTER TABLE `payroll`
  ADD CONSTRAINT `payroll_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`),
  ADD CONSTRAINT `payroll_ibfk_2` FOREIGN KEY (`processed_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `payroll_data`
--
ALTER TABLE `payroll_data`
  ADD CONSTRAINT `payroll_data_ibfk_1` FOREIGN KEY (`payroll_period_id`) REFERENCES `payroll_periods` (`id`),
  ADD CONSTRAINT `payroll_data_ibfk_2` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `payroll_periods`
--
ALTER TABLE `payroll_periods`
  ADD CONSTRAINT `payroll_periods_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `payslips`
--
ALTER TABLE `payslips`
  ADD CONSTRAINT `payslips_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `payslips_ibfk_2` FOREIGN KEY (`period_id`) REFERENCES `payroll_periods` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `performance_decisions`
--
ALTER TABLE `performance_decisions`
  ADD CONSTRAINT `performance_decisions_ibfk_1` FOREIGN KEY (`evaluation_id`) REFERENCES `performance_evaluations` (`evaluation_id`) ON DELETE CASCADE;

--
-- Constraints for table `performance_evaluations`
--
ALTER TABLE `performance_evaluations`
  ADD CONSTRAINT `performance_evaluations_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `performance_reviews`
--
ALTER TABLE `performance_reviews`
  ADD CONSTRAINT `performance_reviews_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `performance_reviews_ibfk_2` FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `qr_codes`
--
ALTER TABLE `qr_codes`
  ADD CONSTRAINT `qr_codes_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `qr_tokens`
--
ALTER TABLE `qr_tokens`
  ADD CONSTRAINT `qr_tokens_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `recognition_nominations`
--
ALTER TABLE `recognition_nominations`
  ADD CONSTRAINT `recognition_nominations_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `recognition_nominations_ibfk_2` FOREIGN KEY (`nominated_by`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `recognition_nominations_ibfk_3` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `recruitment_notes`
--
ALTER TABLE `recruitment_notes`
  ADD CONSTRAINT `recruitment_notes_ibfk_1` FOREIGN KEY (`candidate_id`) REFERENCES `recruitment_candidates` (`candidate_id`) ON DELETE CASCADE;

--
-- Constraints for table `recruitment_pipeline`
--
ALTER TABLE `recruitment_pipeline`
  ADD CONSTRAINT `recruitment_pipeline_ibfk_1` FOREIGN KEY (`vacancy_id`) REFERENCES `job_vacancies` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `recruitment_pipeline_ibfk_2` FOREIGN KEY (`applicant_id`) REFERENCES `applicants` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `recruitment_status_history`
--
ALTER TABLE `recruitment_status_history`
  ADD CONSTRAINT `recruitment_status_history_ibfk_1` FOREIGN KEY (`candidate_id`) REFERENCES `recruitment_candidates` (`candidate_id`) ON DELETE CASCADE;

--
-- Constraints for table `schedules`
--
ALTER TABLE `schedules`
  ADD CONSTRAINT `schedules_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `schedules_ibfk_2` FOREIGN KEY (`shift_id`) REFERENCES `shifts` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `shift_swap_requests`
--
ALTER TABLE `shift_swap_requests`
  ADD CONSTRAINT `shift_swap_requests_ibfk_1` FOREIGN KEY (`requester_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `shift_swap_requests_ibfk_2` FOREIGN KEY (`target_employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `shift_swap_requests_ibfk_3` FOREIGN KEY (`schedule_id`) REFERENCES `employee_schedules` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `shift_swap_requests_ibfk_4` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `timesheets`
--
ALTER TABLE `timesheets`
  ADD CONSTRAINT `timesheets_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `trainings`
--
ALTER TABLE `trainings`
  ADD CONSTRAINT `trainings_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;

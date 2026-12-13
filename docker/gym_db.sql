source /var/www/html/database.sql
USE gym_db;
source /var/www/html/docker/seed.sql
SET @today = CURDATE();
INSERT IGNORE INTO members (member_code, username, password_hash, full_name, email, phone, gender, date_of_birth, address, emergency_contact_name, emergency_contact_phone, plan_id, membership_start, membership_end, status, created_at)
SELECT CONCAT('MBR-', LPAD(s.seq, 4, '0')),
 LOWER(CONCAT(f.n, '.', l.n, s.seq)), '$2y$10$iSsORWVvMcKNvU9LKBF6TOR.QMTw9q.M3aMRakY38zx1yTXo3RmQy',
 CONCAT(f.n, ' ', l.n), LOWER(CONCAT(f.n, '.', l.n, s.seq, '@example.com')),
 CONCAT('01', LPAD(s.seq * 7919 % 100000000, 8, '0')), IF(s.seq % 2, 'male', 'female'),
 @today - INTERVAL (18 + s.seq % 45) YEAR - INTERVAL (s.seq * 13 % 365) DAY,
 CONCAT(s.seq % 250 + 1, ', Jalan ', ELT(s.seq % 8 + 1, 'Gaya','Tuaran','Kepayan','Lintas','Coastal','Damai','Penampang','Sulaman'), ', ', ELT(s.seq % 4 + 1, 'Kota Kinabalu','Putatan','Penampang','Tuaran'), ', Sabah'),
 IF(s.seq % 3, CONCAT(ELT(s.seq % 6 + 1, 'Sara','Omar','Grace','Daniel','Ivy','Ryan'), ' ', l.n), NULL),
 IF(s.seq % 3, CONCAT('01', LPAD(s.seq * 6151 % 100000000, 8, '0')), NULL),
 NULL, NULL, NULL, 'active', @today - INTERVAL (s.seq * 7 % 380) DAY
FROM seq_1_to_1200 s
JOIN (SELECT seq k, ELT(seq, 'Adam','Aisha','Amelia','Arjun','Chloe','Daniel','Elena','Ella','Emma','Ethan','Farah','Felix','Freya','Gabriel','Grace','Hana','Hugo','Isaac','Isla','Ivy','James','Kenji','Leah','Leo','Liam','Lucas','Maya','Mia','Nathan','Nina','Nurul','Olivia','Omar','Priya','Ruby','Ryan','Samuel','Sara','Siti','Zara') n FROM seq_1_to_40) f ON f.k = s.seq % 40 + 1
JOIN (SELECT seq k, ELT(seq, 'Tan','Lim','Wong','Lee','Chong','Ong','Ismail','Abdullah','Raman','Patel','Khan','Ahmed','Garcia','Lopez','Smith','Brown','Novak','Silva','Costa','Reyes','Kim','Chen','Sato','Larsen','Murphy','Hughes','Fischer','Walker','Rossi','Nguyen','Yusof','Gomez','Bakar') n FROM seq_1_to_33) l ON l.k = s.seq % 33 + 1;
CREATE TEMPORARY TABLE mp AS
SELECT m.id, 44 + m.id % 4 plan_id, DATE(m.created_at) d0,
 ELT(m.id % 4 + 1, 30, 30, 90, 365) dur, ELT(m.id % 4 + 1, 'Student Monthly','Frost Monthly','Glacier Quarterly','Polar Annual') pname,
 ELT(m.id % 4 + 1, 99, 150, 399, 1399) price, (m.id % 11 = 0) lapsed, (m.id % 17 = 0) noplan
FROM members m WHERE m.member_code REGEXP '^MBR-[0-9]{4}$' AND m.id > 0;
INSERT INTO membership_history (member_id, plan_id, plan_name, action, start_date, end_date, price, recorded_by, created_at)
SELECT mp.id, mp.plan_id, mp.pname, IF(k.seq = 0, 'assign', 'renew'),
 mp.d0 + INTERVAL (k.seq * mp.dur) DAY, mp.d0 + INTERVAL ((k.seq + 1) * mp.dur - 1) DAY, mp.price,
 (SELECT id FROM admins ORDER BY id LIMIT 1), mp.d0 + INTERVAL (k.seq * mp.dur) DAY - INTERVAL (mp.id % 4) DAY + INTERVAL 10 HOUR
FROM mp JOIN seq_0_to_15 k
WHERE mp.noplan = 0 AND mp.d0 + INTERVAL (k.seq * mp.dur) DAY <= @today AND (mp.lapsed = 0 OR k.seq < 2);
UPDATE members m JOIN (SELECT member_id, MAX(plan_id) p, MIN(start_date) s, MAX(end_date) e FROM membership_history GROUP BY member_id) h ON h.member_id = m.id
SET m.plan_id = h.p, m.membership_start = h.s, m.membership_end = h.e, m.status = IF(h.e < @today, 'inactive', 'active'),
 m.last_login_at = IF(h.e >= @today, @today - INTERVAL (m.id % 20) DAY + INTERVAL 9 HOUR, NULL);
INSERT IGNORE INTO class_schedules (class_id, trainer_id, schedule_date, start_time, end_time, room, capacity, status)
SELECT c.id, t.id, @today + INTERVAL (CAST(s.seq AS SIGNED) - 42) DAY, ELT(s.seq % 4 + 1, '07:00:00','12:00:00','18:00:00','19:30:00'),
 ELT(s.seq % 4 + 1, '08:00:00','13:00:00','19:00:00','20:30:00'), ELT(s.seq % 4 + 1, 'Studio A','Studio B','Gym A','Studio C'), 20,
 IF(s.seq < 42, 'completed', 'scheduled')
FROM seq_0_to_55 s
JOIN (SELECT id, ROW_NUMBER() OVER (ORDER BY id) r, COUNT(*) OVER () n FROM fitness_classes WHERE status = 'active') c ON c.r = s.seq % c.n + 1
JOIN (SELECT id, ROW_NUMBER() OVER (ORDER BY id) r, COUNT(*) OVER () n FROM trainers WHERE status = 'active') t ON t.r = s.seq % t.n + 1;
INSERT IGNORE INTO bookings (schedule_id, member_id, status, booked_at)
SELECT cs.id, m.id,
 IF(cs.status = 'completed', IF((m.id + cs.id) % 6 = 0, 'no_show', IF((m.id + cs.id) % 9 = 0, 'cancelled', 'attended')), IF((m.id + cs.id) % 10 = 0, 'cancelled', 'booked')),
 TIMESTAMP(cs.schedule_date) - INTERVAL (1 + m.id % 5) DAY + INTERVAL 9 HOUR
FROM class_schedules cs JOIN members m ON m.status = 'active' AND (m.id * 31 + cs.id * 17) % 60 < 1

;
INSERT IGNORE INTO membership_requests (member_id, plan_id, status, created_at)
SELECT id, 44 + id % 4, 'pending', @today - INTERVAL (id % 6) DAY FROM members WHERE plan_id IS NULL LIMIT 12;

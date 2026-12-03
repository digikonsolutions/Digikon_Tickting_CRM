# Plan hours (monthly pool)

- Each plan runs in months counted from the contract start date. "Hours per month" is one shared pool for the whole agency for that month. There is no weekly allowance.
- Days given to projects cannot add up to more than the pool in a plan month. A new project request cannot ask for more than is still free.
- Time actually logged (including running timers) uses the pool up. When it is used up the plan ends at once, even with days left: the contract becomes Expired, running timers stop, and nothing new can be booked, started or logged. The owner and administrators are told. Projects and history stay.
- To renew: set the contract Active again with a new start and end date (or more hours). With the same dates and hours it ends again at the next check.
- Running timers are checked every five minutes by `php artisan plans:check-hours`, so the scheduler must be running.
- Each employee's physical limits (6 h a day, Monday to Saturday) still apply when days are planned.

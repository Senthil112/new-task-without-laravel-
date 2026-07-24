ALTER TABLE tasks
    ADD COLUMN parent_id INT NULL DEFAULT NULL AFTER project_id;
 
ALTER TABLE tasks
    ADD CONSTRAINT fk_tasks_parent
    FOREIGN KEY (parent_id) REFERENCES tasks(id)
    ON DELETE CASCADE;
 
ALTER TABLE tasks
    ADD INDEX idx_tasks_parent (parent_id);



    No worries — here's the simple way to do it. Since your site runs on localhost, you're almost certainly using XAMPP, WAMP, or MAMP, which all come with a tool called phpMyAdmin for managing your database through a browser (no command line needed).

Step-by-step (phpMyAdmin):

Open your browser and go to: http://localhost/phpmyadmin
On the left sidebar, click on your database (the one your db.php connects to — check db.php for the database name if you're not sure).
Click the "SQL" tab near the top of the page.
Open the migration_add_parent_id.sql file I gave you (in any text editor), copy all the text inside it.
Paste it into the big text box in phpMyAdmin's SQL tab.
Click the "Go" button (bottom right).
You should see a green success message. That's it — done.

To double check it worked: click on your tasks table in the left sidebar, then click "Structure" — you should now see a parent_id column in the list.

A couple of things to check before you do this:
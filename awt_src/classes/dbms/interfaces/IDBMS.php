<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: IDBMS.php
 * Created: 11/12/2026, 17:37
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace dbms\interfaces;

interface IDBMS
{
    public function open(string $name = 'default'): IDatabaseConnection;

    public function connection(string $name = 'default'): IDatabaseConnection;
}

<?php
declare(strict_types=1);
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2018-2019 Carlos Garcia Gomez <neorazorx@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 * 
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */
require_once 'base/fs_list_filter.php';

/**
 * Description of fs_list_filter_date
 *
 * @author Carlos García Gómez <neorazorx@gmail.com>
 */
class fs_list_filter_date extends fs_list_filter
{

    /**
     *
     * @var string
     */
    protected $operation;

    /**
     * 
     * @param string $col_name
     * @param string $label
     * @param string $operation
     */
    public function __construct($col_name, $label, $operation)
    {
        parent::__construct($col_name, $label);
        $this->operation = $operation;
    }

    /**
     * 
     * @return string
     */
    public function get_where()
    {
        /// necesitamos un modelo, el que sea, para llamar a su función var2str()
        $fs_log = new fs_log();
        return $this->value ? ' AND ' . $this->col_name . ' ' . $this->operation . ' ' . $fs_log->var2str($this->value) : '';
    }

    /**
     * 
     * @return string
     */
    public function name()
    {
        switch ($this->operation) {
            case '>':
            case '>=':
                return parent::name() . '_gt';

            case '<':
            case '<=':
                return parent::name() . '_lt';

            default:
                return parent::name();
        }
    }

    /**
     * 
     * @return string
     */
    public function show()
    {
        return '<div class="form-group">'
            . '<div class="input-group">'
            . '<span class="input-group-addon">'
            . '<span class="glyphicon glyphicon-calendar"></span>'
            . '</span>'
            . '<input type="date" name="' . $this->name() . '" value="' . htmlspecialchars((string) self::date_to_iso($this->value), ENT_QUOTES, 'UTF-8') . '" class="form-control" placeholder="'
            . $this->label . '" autocomplete="off" onchange="this.form.submit()">'
            . '</div>'
            . '</div>';
    }

    /**
     * Converts a model date string (d-m-Y) to the ISO format (Y-m-d) required
     * by native <input type="date"> fields. Strict: only the exact d-m-Y shape
     * passes checkdate() and is converted; anything else is returned
     * unchanged. Same semantics as the Twig date_iso filter (see also
     * fs_edit_form::date_to_iso, now provided by the legacy_support plugin).
     *
     * @param mixed $value
     *
     * @return mixed
     */
    private static function date_to_iso($value)
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }

        if (preg_match('/^(\d{1,2})-(\d{1,2})-(\d{4})$/', $value, $matches)
            && checkdate((int) $matches[2], (int) $matches[1], (int) $matches[3])
        ) {
            return sprintf('%04d-%02d-%02d', $matches[3], $matches[2], $matches[1]);
        }

        return $value;
    }
}

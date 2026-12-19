<?php

namespace App\Utils;

use App\Project;
use App\ProjectTask;
use App\ProjectTaskComment;
use App\ProjectTimeLog;
use DB;

class ProjectUtil extends Util
{
    const TASK_STATUSES = ['todo', 'in_progress', 'review', 'done'];

    public function createProject(array $input, $business_id, $user_id)
    {
        $this->assertBelongsToBusiness($business_id, ['contacts' => $input['contact_id'] ?? null]);

        return Project::create([
            'business_id' => $business_id,
            'name' => $input['name'],
            'description' => $input['description'] ?? null,
            'contact_id' => $input['contact_id'] ?? null,
            'status' => 'active',
            'start_date' => $input['start_date'] ?? null,
            'end_date' => $input['end_date'] ?? null,
            'created_by' => $user_id,
        ]);
    }

    public function updateProject($project_id, array $input, $business_id)
    {
        $project = Project::where('business_id', $business_id)->findOrFail($project_id);
        $this->assertBelongsToBusiness($business_id, ['contacts' => $input['contact_id'] ?? null]);
        $project->fill([
            'name' => $input['name'],
            'description' => $input['description'] ?? null,
            'contact_id' => $input['contact_id'] ?? null,
            'status' => $input['status'] ?? $project->status,
            'start_date' => $input['start_date'] ?? null,
            'end_date' => $input['end_date'] ?? null,
        ]);
        $project->save();

        return $project;
    }

    public function createTask(array $input, $project_id, $user_id)
    {
        $project = \App\Project::findOrFail($project_id);
        $this->assertBelongsToBusiness($project->business_id, ['users' => $input['assigned_to'] ?? null]);
        if (! empty($input['parent_task_id']) && ! ProjectTask::where('project_id', $project_id)->where('id', $input['parent_task_id'])->exists()) {
            throw new \App\Exceptions\CrossBusinessReferenceException();
        }

        return ProjectTask::create([
            'project_id' => $project_id,
            'parent_task_id' => $input['parent_task_id'] ?? null,
            'title' => $input['title'],
            'description' => $input['description'] ?? null,
            'status' => 'todo',
            'assigned_to' => $input['assigned_to'] ?? null,
            'due_date' => $input['due_date'] ?? null,
            'created_by' => $user_id,
        ]);
    }

    /**
     * A task of one of this business's projects (tasks have no business_id
     * of their own).
     */
    public function findTask($task_id, $business_id)
    {
        return ProjectTask::whereHas('project', function ($q) use ($business_id) {
            $q->where('business_id', $business_id);
        })->findOrFail($task_id);
    }

    /**
     * Limits a projects query to what the current user may see: everything
     * with project.view_all, otherwise the projects they created or have a
     * task assigned in.
     */
    public function restrictToVisible($query, $user = null)
    {
        $user = $user ?: auth()->user();
        if ($user->can('project.view_all')) {
            return $query;
        }

        return $query->where(function ($q) use ($user) {
            $q->where('projects.created_by', $user->id)
                ->orWhereExists(function ($sub) use ($user) {
                    $sub->select(DB::raw(1))->from('project_tasks as pt_vis')
                        ->whereColumn('pt_vis.project_id', 'projects.id')
                        ->where('pt_vis.assigned_to', $user->id);
                });
        });
    }

    /**
     * A task of a project the current user may see (404 otherwise).
     */
    public function findVisibleTask($task_id, $business_id)
    {
        $task = $this->findTask($task_id, $business_id);
        $this->restrictToVisible(\App\Project::where('projects.id', $task->project_id))->firstOrFail();

        return $task;
    }

    public function updateTaskStatus($task_id, $status, $business_id)
    {
        if (! in_array($status, self::TASK_STATUSES, true)) {
            throw new \InvalidArgumentException(__('project.error_invalid_task_status'));
        }

        $task = $this->findTask($task_id, $business_id);
        $task->status = $status;
        $task->save();

        return $task;
    }

    public function addComment($task_id, $comment, $user_id)
    {
        $comment = trim((string) $comment);
        if ($comment === '') {
            throw new \InvalidArgumentException(__('project.error_empty_comment'));
        }

        return ProjectTaskComment::create([
            'project_task_id' => $task_id,
            'comment' => $comment,
            'created_by' => $user_id,
        ]);
    }

    public function logTime($task_id, $user_id, $log_date, $hours, $notes = null)
    {
        $hours = (float) $hours;
        if ($hours <= 0 || $hours > 24) {
            throw new \InvalidArgumentException(__('project.error_invalid_hours'));
        }

        $date = is_string($log_date) ? \DateTime::createFromFormat('!Y-m-d', $log_date) : false;
        if (! $date || $date->format('Y-m-d') !== $log_date) {
            throw new \InvalidArgumentException(__('project.error_invalid_log_date'));
        }

        return ProjectTimeLog::create([
            'project_task_id' => $task_id,
            'user_id' => $user_id,
            'log_date' => $log_date,
            'hours' => $hours,
            'notes' => $notes,
        ]);
    }
}

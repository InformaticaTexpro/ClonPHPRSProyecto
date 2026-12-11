<?php
declare(strict_types=1);

final class JefaturaComercialScopeService
{
    public function __construct(private Database $db) {}

    private function profileUsers(string $profile, bool $vendors, ?int $supervisor = null): array
    {
        $sql = 'SELECT u.id,u.nombre,u.area FROM usuario u
            WHERE u.is_active=1 AND EXISTS (SELECT 1 FROM usuario_perfil up JOIN perfil p ON p.id=up.perfil_id
                WHERE up.usuario_id=u.id AND up.activo=1 AND p.activo=1 AND p.codigo=?)';
        $params = [$profile];
        if ($vendors) $sql .= " AND EXISTS (SELECT 1 FROM usuario_vendedor v WHERE v.usuario_id=u.id
            AND TRIM(v.cod_vendedor)<>'' AND UPPER(TRIM(v.tipo)) IN ('P','C'))";
        if ($supervisor !== null) {
            $sql .= ' AND EXISTS (SELECT 1 FROM jefatura_comercial_supervision j WHERE j.vendedor_usuario_id=u.id AND j.supervisor_usuario_id=? AND j.activo=1)';
            $params[] = $supervisor;
        }
        $users = $this->db->fetchAll($sql . ' ORDER BY u.nombre,u.id', $params);
        if (!$vendors || !$users) return $users;
        $ids = array_column($users, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $codes = [];
        foreach ($this->db->fetchAll("SELECT DISTINCT usuario_id,TRIM(cod_vendedor) AS cod_vendedor,tipo FROM usuario_vendedor
            WHERE usuario_id IN ($in) AND TRIM(cod_vendedor)<>'' AND UPPER(TRIM(tipo)) IN ('P','C') ORDER BY cod_vendedor", $ids) as $row) {
            $codes[$row['usuario_id']][] = $row;
        }
        foreach ($users as &$user) $user['codigos'] = $codes[$user['id']] ?? [];
        unset($user);
        return $users;
    }

    public function supervisedUsers(int $supervisor): array { return $this->profileUsers('ventas', true, $supervisor); }

    public function identidadesComerciales(): array
    {
        return $this->db->fetchAll("SELECT u.id AS usuarioId,u.nombre,TRIM(v.cod_vendedor) AS codigo,
            j.supervisor_usuario_id AS supervisorId
            FROM usuario_vendedor v JOIN usuario u ON u.id=v.usuario_id
            LEFT JOIN jefatura_comercial_supervision j ON j.vendedor_usuario_id=u.id AND j.activo=1
            WHERE TRIM(v.cod_vendedor)<>''
            ORDER BY CASE WHEN UPPER(TRIM(v.tipo))='P' THEN 0 ELSE 1 END,u.is_active DESC,u.id");
    }

    public function adminContext(): array
    {
        return ['supervisores'=>$this->profileUsers('jefe_comercial', false), 'vendedoresElegibles'=>$this->profileUsers('ventas', true),
            'asignacionesActivas'=>$this->db->fetchAll('SELECT supervisor_usuario_id,vendedor_usuario_id FROM jefatura_comercial_supervision WHERE activo=1 ORDER BY supervisor_usuario_id,vendedor_usuario_id')];
    }

    public function replaceTeam(int $supervisor, mixed $rawIds, int $actor): array
    {
        if (!is_array($rawIds) || !array_is_list($rawIds)) throw new RuntimeException('Indique una lista de vendedores.', 422);
        $ids = [];
        foreach ($rawIds as $raw) {
            $id = filter_var($raw, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (is_bool($raw) || $id === false || $id === $supervisor) throw new RuntimeException('Vendedor inválido o auto-supervisión.', 422);
            $ids[$id] = $id;
        }
        $pdo = $this->db->mysql();
        $pdo->beginTransaction();
        try {
            // Todas las ediciones toman el mismo bloqueo, incluidas transferencias entre equipos.
            $this->db->fetchOne("SELECT id FROM perfil WHERE codigo='jefe_comercial' FOR UPDATE");
            $context = $this->adminContext();
            if (!in_array($supervisor, array_map('intval',array_column($context['supervisores'],'id')),true)
                || array_diff($ids,array_column($context['vendedoresElegibles'],'id'))) {
                throw new RuntimeException('El supervisor o los vendedores ya no son elegibles.', 422);
            }
            foreach ($context['asignacionesActivas'] as $row) {
                $vendor = (int)$row['vendedor_usuario_id'];
                $owner = (int)$row['supervisor_usuario_id'];
                if (($owner === $supervisor) === isset($ids[$vendor])) continue;
                $this->db->execute('UPDATE jefatura_comercial_supervision SET activo=0,actualizado_por=? WHERE supervisor_usuario_id=? AND vendedor_usuario_id=?',[$actor,$owner,$vendor]);
            }
            foreach ($ids as $id) {
                $this->db->execute('INSERT INTO jefatura_comercial_supervision (supervisor_usuario_id,vendedor_usuario_id,creado_por,actualizado_por)
                    VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE actualizado_por=IF(activo=0,VALUES(actualizado_por),actualizado_por),activo=1',[$supervisor,$id,$actor,$actor]);
            }
            $context = $this->adminContext();
            $pdo->commit();
            return $context;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}

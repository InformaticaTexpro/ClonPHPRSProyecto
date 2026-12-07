<?php
declare(strict_types=1);

final class JefaturaClientesClasificados
{
    public const CLASES = ['nuevos', 'recuperados'];
    private const TTL = 900;
    private ?string $key = null;

    public function construir(iterable $events, array $team, iterable $periodMonths): array
    {
        $months = $customers = $vendors = $identities = $identitiesByMonth = [];
        foreach ($periodMonths as $month) {
            $months[$month['key']] = [
                'mes'=>$month['key'], 'parcial'=>$month['parcial'],
                'nuevosCantidad'=>0, 'nuevosVenta'=>0.0, 'recuperadosCantidad'=>0, 'recuperadosVenta'=>0.0
            ];
        }
        foreach ($events as [$kind, $identity, $event, $responsibles]) {
            $clientId = hash('sha256', $identity);
            $month = $event['periodo'];
            $identities[$kind][$clientId] = true;
            $identitiesByMonth[$month][$kind][$clientId] = true;
            foreach ($responsibles as $vendorId => $_) {
                $client = &$customers[$kind][$vendorId][$clientId];
                if (!$client || $event['fecha'] < $client['fecha']) {
                    $client = [
                        'id'=>$clientId, 'cliente'=>$event['cliente'], 'rut'=>$event['rut'], 'codigo'=>$event['codigoCliente'],
                        'fecha'=>$event['fecha'], 'ultimaCompra'=>$event['ultimaCompra'] ?? null,
                        'diasInactividad'=>$event['diasInactividad'] ?? null
                    ] + ($client ?? ['documentos'=>[]]);
                }
                foreach ($event['folios'] as $document) {
                    $parts = array_column($document['atribuciones'], 'ventaAsignada', 'usuarioId');
                    if (!isset($parts[$vendorId])) continue;
                    $docId = $document['tipo'] . ':' . $document['NroInt'];
                    if (isset($client['documentos'][$docId]) && $client['documentos'][$docId]['mesEvento'] <= $month) continue;
                    $client['documentos'][$docId] = [
                        'tipo'=>$document['tipo'], 'nroInt'=>(string)$document['NroInt'], 'folio'=>(string)$document['folio'],
                        'cliente'=>$document['cliente'], 'codigoCliente'=>$document['clienteCodigo'],
                        'fecha'=>$document['fecha'], 'vendedor'=>$document['vendedor'], 'ventaOriginal'=>(float)$document['original'],
                        'ventaAtribuida'=>(float)$parts[$vendorId], 'mesEvento'=>$month
                    ];
                }
                unset($client);
            }
        }

        $counts = $totals = $rankings = [];
        foreach (self::CLASES as $kind) {
            $counts[$kind] = count($identities[$kind] ?? []);
            foreach ($months as $month => &$row) $row[$kind . 'Cantidad'] = count($identitiesByMonth[$month][$kind] ?? []);
            unset($row);
            foreach ($customers[$kind] ?? [] as $id => $list) {
                $amount = 0.0;
                foreach ($list as $client) {
                    $amount += array_sum(array_column($client['documentos'], 'ventaAtribuida'));
                    foreach ($client['documentos'] as $document) {
                        $months[$document['mesEvento']][$kind . 'Venta'] += $document['ventaAtribuida'];
                    }
                }
                $vendors[$kind][] = ['id'=>$id,'nombre'=>$team[$id]['nombre'],'clientes'=>count($list),'ventaAtribuida'=>$amount];
            }
            $ranking = $vendors[$kind] ?? [];
            usort($ranking, static fn(array $a,array $b): int => ($b['ventaAtribuida'] <=> $a['ventaAtribuida']) ?: strcasecmp($a['nombre'],$b['nombre']));
            $total = (float)array_sum(array_column($ranking,'ventaAtribuida'));
            foreach ($ranking as &$row) $row['participacion'] = abs($total) > 0.000001 ? $row['ventaAtribuida'] / $total * 100 : null;
            unset($row);
            $rankings[$kind] = $ranking;
            $totals[$kind] = $total;
        }
        return ['clientes'=>$counts, 'meses'=>array_values($months), 'ranking'=>$rankings, 'venta'=>$totals, 'detalle'=>$customers];
    }

    public function guardar(array $detalle, string $scope): ?string
    {
        if (!$detalle) return null;
        $token = bin2hex(random_bytes(24));
        $key = $this->key();
        $iv = random_bytes(12);
        $plain = json_encode($detalle, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $scope);
        if ($cipher === false || @file_put_contents($this->file($token), $iv . $tag . $cipher, LOCK_EX) === false) {
            throw new RuntimeException('No se pudo guardar el detalle del análisis.', 500);
        }
        foreach (glob($this->file('*')) ?: [] as $file) {
            if (@filemtime($file) < time() - self::TTL) @unlink($file);
        }
        return $token;
    }

    public function cargar(string $token, string $scope): array
    {
        if (!preg_match('/^[0-9a-f]{48}$/D', $token)) throw new RuntimeException('Detalle no autorizado.', 403);
        $file = $this->file($token);
        if (!is_file($file)) throw new RuntimeException('Detalle no autorizado.', 403);
        if (@filemtime($file) < time() - self::TTL) {
            @unlink($file);
            throw new RuntimeException('El análisis venció. Actualice el Dashboard.', 409);
        }
        $value = @file_get_contents($file);
        if ($value === false || strlen($value) < 29) throw new RuntimeException('Detalle no autorizado.', 403);
        $plain = openssl_decrypt(substr($value,28), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, substr($value,0,12), substr($value,12,16), $scope);
        if ($plain === false) throw new RuntimeException('Detalle no autorizado.', 403);
        return json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
    }

    private function key(): string
    {
        if ($this->key !== null) return $this->key;
        $secret = (string)env('JWT_SECRET', '');
        if ($secret === '' && PHP_SAPI !== 'cli') throw new RuntimeException('Sin clave del análisis comercial.', 500);
        return $this->key = $secret === '' ? random_bytes(32) : hash('sha256','jefatura-clasificacion:' . $secret,true);
    }

    private function file(string $token): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jc-clasificacion-' . substr(hash('sha256',$this->key()),0,20) . '-' . $token;
    }
}
